<?php
declare(strict_types=1);
require_once __DIR__ . '/runtime_guard.php';
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/schema_migrations.php';
require_once __DIR__ . '/nationalities.php';
require_once __DIR__ . '/hotel_map.php';
date_default_timezone_set('Asia/Tokyo');
require_once __DIR__.'/invitations.php';
$scriptName=defined('GUEST_ENTRY')?GUEST_ENTRY:basename((string)($_SERVER['SCRIPT_NAME']??''));
$isDirect=(array_key_exists('o',$_GET)||array_key_exists('o',$_POST))
    &&in_array($scriptName,['index.php','index','submit.php','submit'],true);
$isDemo=!$isDirect&&(array_key_exists('demo',$_GET)||array_key_exists('demo',$_POST))
    &&in_array($scriptName,['index.php','index','submit.php','submit'],true);
if($isDemo)require_once __DIR__.'/sandbox.php';
if(!defined('REG_API')&&!$isDemo){
session_name('hotel_v3');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'path' => '/']);
session_start();
}
define('PRIVATE_DIR',$isDemo?sandbox_guest_dir($scriptName):__DIR__.'/private');
define('FILE_DIR',PRIVATE_DIR.'/files');
define('DB_FILE',PRIVATE_DIR.'/hotel.sqlite');
require_once __DIR__ . '/registration_tokens.php';
foreach ([PRIVATE_DIR, FILE_DIR] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0700, true);
}
$dbExisted=is_file(DB_FILE);
$db = new SQLite3(DB_FILE);
$db->enableExceptions(true);
$db->busyTimeout(5000);
$db->exec('PRAGMA foreign_keys=ON');
$existingTables=(int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
$metaTable=(int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='app_meta'");
$installed=$metaTable>0&&(int)$db->querySingle("SELECT COUNT(*) FROM app_meta WHERE key='application' AND value='".APP_APPLICATION."'")===1;
if($dbExisted&&$existingTables>0&&!$installed){
    http_response_code(500);
    $uiLanguage=is_string($_GET['lang']??null)?$_GET['lang']:($_SESSION['lang']??'zh');
    exit($uiLanguage==='ja'?'既存のデータベースが見つかりました。新規インストールでは旧データを移行・上書きしません。空のディレクトリにインストールしてください。':'检测到已有数据库。全新安装不会迁移或覆盖旧数据，请在新的空目录中安装。');
}
if(!$installed&&$isDemo)sandbox_invalid();
if(!$installed){
    $db->exec('BEGIN IMMEDIATE');
    $initializedWhileWaiting=(int)$db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='app_meta'");
    if(!$initializedWhileWaiting){
    $db->exec("CREATE TABLE app_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
INSERT INTO app_meta(key,value) VALUES('application','".APP_APPLICATION."'),('schema_version','1');
CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE admins (id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL);
CREATE TABLE hotels (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, folder_key TEXT NOT NULL UNIQUE, address TEXT NOT NULL DEFAULT '', phone TEXT NOT NULL DEFAULT '', map_url TEXT NOT NULL DEFAULT '', map_embed TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)));
CREATE TABLE bookings (id INTEGER PRIMARY KEY AUTOINCREMENT, reference TEXT NOT NULL UNIQUE, arrival TEXT NOT NULL, departure TEXT NOT NULL, actual_arrival TEXT NOT NULL DEFAULT '', actual_departure TEXT NOT NULL DEFAULT '', room TEXT NOT NULL DEFAULT '', remarks TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, deleted_at TEXT, guest_count INTEGER NOT NULL CHECK(guest_count BETWEEN 1 AND 10), request_key TEXT UNIQUE, hotel_id INTEGER NOT NULL REFERENCES hotels(id));
CREATE TABLE guests (id INTEGER PRIMARY KEY AUTOINCREMENT, booking_id INTEGER NOT NULL REFERENCES bookings(id) ON DELETE CASCADE, name TEXT NOT NULL, nationality TEXT NOT NULL, address TEXT NOT NULL, contact TEXT NOT NULL, sex TEXT NOT NULL DEFAULT '', age INTEGER, passport TEXT NOT NULL DEFAULT '', resident INTEGER NOT NULL DEFAULT 0, previous_place TEXT NOT NULL DEFAULT '', next_place TEXT NOT NULL DEFAULT '', passport_mode TEXT NOT NULL DEFAULT '');
CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, guest_id INTEGER NOT NULL REFERENCES guests(id) ON DELETE CASCADE, stored_name TEXT NOT NULL UNIQUE, original_name TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL);
CREATE TABLE login_throttle (address TEXT PRIMARY KEY, failures INTEGER NOT NULL DEFAULT 0, blocked_until INTEGER NOT NULL DEFAULT 0);
CREATE TABLE reference_counters (day TEXT PRIMARY KEY, last_number INTEGER NOT NULL);
CREATE INDEX guests_booking ON guests(booking_id);
CREATE INDEX files_guest ON files(guest_id);"
);
$db->exec('CREATE INDEX bookings_dates ON bookings(arrival, departure); CREATE INDEX bookings_hotel ON bookings(hotel_id,arrival,departure)');
$db->exec('COMMIT');
    }else{$db->exec('COMMIT');}
}
$schemaValue=(string)$db->querySingle("SELECT value FROM app_meta WHERE key='schema_version'");
$uiLanguage=is_string($_GET['lang']??null)?$_GET['lang']:($_SESSION['lang']??'zh');
if(!preg_match('/\A[1-9][0-9]*\z/',$schemaValue)){
    http_response_code(500);
    exit($uiLanguage==='ja'?'データベースのスキーマバージョンを確認できません。':'无法识别数据库结构版本，程序已停止。');
}
$currentSchemaVersion=(int)$schemaValue;
if($isDemo&&$currentSchemaVersion!==APP_SCHEMA_VERSION)sandbox_invalid();
if($currentSchemaVersion>APP_SCHEMA_VERSION){
    http_response_code(500);
    exit($uiLanguage==='ja'?'このデータベースは新しいプログラムで更新されています。古いプログラムで開かないでください。':'数据库版本高于当前程序版本，请勿用旧程序打开。');
}
if($currentSchemaVersion<APP_SCHEMA_VERSION){
    $steps=v3_schema_migrations();
    try{
        validate_v3_migration_path($currentSchemaVersion,APP_SCHEMA_VERSION,$steps);
        snapshot_before_v3_migration($db,$currentSchemaVersion);
        run_v3_schema_migrations($db,$currentSchemaVersion,APP_SCHEMA_VERSION,$steps);
    }catch(Throwable $error){
        error_log('V3 schema migration failed: '.$error->getMessage());
        http_response_code(500);
        exit($uiLanguage==='ja'?'データベース更新を完了できませんでした。':'数据库升级未完成；请检查升级前的备份后再重试。');
    }
}
$slug=is_string($_GET['hotel']??null)?$_GET['hotel']:(is_string($_POST['hotel']??null)?$_POST['hotel']:'');
$adminContext=in_array(basename((string)($_SERVER['SCRIPT_NAME']??'')),['admin.php','roster_export.php','file.php'],true);
$hotelId=(int)($_GET['hotel_id']??$_POST['hotel_id']??($adminContext?($_SESSION['admin_hotel_id']??0):0));
$defaultHotelId=(int)setting('default_hotel_id');
$currentHotel=$slug!==''?(rows('SELECT * FROM hotels WHERE slug=:slug',['slug'=>$slug])[0]??null):($hotelId? (rows('SELECT * FROM hotels WHERE id=:id',['id'=>$hotelId])[0]??null):($adminContext?null:(rows('SELECT * FROM hotels WHERE id=:id',['id'=>$defaultHotelId])[0]??null)));
$invitation=null;
$linkKey=$isDirect?'o':($isDemo?'demo':'r');
$hasInvitation=$isDirect||$isDemo||array_key_exists('r',$_GET)||array_key_exists('r',$_POST);
if($hasInvitation&&in_array($scriptName,['index.php','index','submit.php','submit'],true)){
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store');
    $isSubmission=in_array($scriptName,['submit.php','submit'],true);
    $linkCode=$isDemo?basename(PRIVATE_DIR):($isSubmission?($_POST[$linkKey]??null):($_GET[$linkKey]??null));
    $serviceFailed=false;
    if($isDirect){
        // PHP collapses repeated query keys. Do not resolve an ambiguous link.
        $directKeys=0;
        foreach(explode('&',$_SERVER['QUERY_STRING']??'') as $part){
            $key=urldecode(explode('=',$part,2)[0]);
            if($key==='o'||str_starts_with($key,'o['))$directKeys++;
        }
        $conflict=$directKeys!==($isSubmission?0:1) || array_intersect_key($_GET+$_POST,['r'=>true,'demo'=>true,'hotel_id'=>true])
            || isset($_GET['hotel']) || isset($_FILES['o'])
            || ($isSubmission?isset($_GET['o']):($_POST!==[] || ($_SERVER['REQUEST_METHOD']??'')==='POST'));
        if(!$conflict && is_string($linkCode) && $linkCode!==''){
            try{
                if(!is_file(__DIR__.'/hostex_direct.php'))throw new RuntimeException();
                require_once __DIR__.'/hostex_direct.php';
                $invitation=hx_direct_resolve($linkCode);
            }catch(Throwable $error){
                $serviceFailed=true;
            }
        }
    }elseif(is_string($linkCode)&&$linkCode!==''&&!array_key_exists('hotel',$_GET)&&!array_key_exists('hotel_id',$_GET)
        &&!array_key_exists('hotel_id',$_POST)&&!($isSubmission&&array_key_exists('r',$_GET))){
        $invitation=invitation_resolve($linkCode);
    }
    $currentHotel=$invitation?rows('SELECT * FROM hotels WHERE id=:id AND active=1',['id'=>(int)$invitation['hotel_id']])[0]??null:null;
    if($isDirect && $currentHotel)$currentHotel['map_embed']=''; // No third-party loads on direct links.
    if(!$currentHotel){
        if($isDemo)sandbox_invalid();
        require_once __DIR__.'/languages.php';
        $code=guest_language_code($_POST['lang']??null)??guest_language_code($isDemo?null:($_COOKIE['hotel_guest_lang']??null))
            ??guest_language_code($_GET['lang']??null)??guest_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE']??'');
        require_once __DIR__.'/guest_messages.php';
        $text=$serviceFailed?direct_unavailable($code):match($code){
            'zh'=>'登记链接已失效，请联系住宿方。','zh-TW'=>'登記連結已失效，請聯絡住宿方。',
            'ja'=>'この登録リンクは無効です。宿泊施設にお問い合わせください。',
            'ko'=>'등록 링크가 유효하지 않습니다. 숙소에 문의해 주세요.',
            default=>'This registration link is no longer valid. Please contact your host.'};
        http_response_code($serviceFailed?503:410);
        header('Content-Language: '.($code==='zh'?'zh-CN':$code));
        if($isSubmission){header('Content-Type: application/json; charset=utf-8');exit(json_encode(['ok'=>false,'error'=>$text],JSON_UNESCAPED_UNICODE));}
        exit('<!doctype html><html lang="'.e($code).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($text).'</title><main style="font:18px/1.6 system-ui;padding:8vw">'.e($text).'</main></html>');
    }
}

if(!$currentHotel&&in_array($scriptName,['index.php','submit.php'],true)){http_response_code(404);exit('Hotel not found');}
if(!$currentHotel)$currentHotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$defaultHotelId])[0]??['id'=>0,'name'=>'','slug'=>'','address'=>'','phone'=>'','map_url'=>'','map_embed'=>'','active'=>0,'folder_key'=>''];
function hotels(): array { return rows('SELECT * FROM hotels ORDER BY id'); }
function current_hotel(): array { global $currentHotel; return $currentHotel; }
function current_script_directory(): string { return rtrim(str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/admin.php'))),'/'); }
function default_hotel_id(): int { return (int)setting('default_hotel_id'); }
function hotel_url(array $hotel,string $page='index.php'): string { $path=current_script_directory().'/'.$page;if((int)$hotel['id']!==default_hotel_id())$path.='?hotel='.rawurlencode($hotel['slug']);$host=(string)($_SERVER['HTTP_HOST']??'');if(!preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::\d{1,5})?\z/i',$host))return $path;$scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';return $scheme.'://'.$host.$path; }
function hotel_file_dir(int $id): string { $hotel=rows('SELECT folder_key FROM hotels WHERE id=:id',['id'=>$id])[0]??null;if(!$hotel)throw new RuntimeException('Hotel not found');return FILE_DIR.'/'.preg_replace('/[^\p{L}\p{N}_-]/u','-',(string)$hotel['folder_key']); }
function guest_file_path(string $name,int $bookingId): string { $booking=rows('SELECT hotel_id FROM bookings WHERE id=:id',['id'=>$bookingId])[0]??null;return $booking?hotel_file_dir((int)$booking['hotel_id']).'/'.$name:''; }
function require_booking_hotel(int $bookingId): array { $hotelId=(int)($_POST['hotel_id']??$_GET['hotel_id']??$_SESSION['admin_hotel_id']??current_hotel()['id']);$booking=rows('SELECT * FROM bookings WHERE id=:id AND hotel_id=:hotel',['id'=>$bookingId,'hotel'=>$hotelId])[0]??null;if(!$booking)throw new RuntimeException(t('输入内容过长或格式错误。'));return $booking; }
require_once __DIR__.'/roster.php';
require_once __DIR__.'/desk.php';
if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
require_once __DIR__.'/languages.php';
$publicForm=in_array($scriptName,['index.php','submit.php','index','submit'],true);
if($publicForm){
    // Submit in the language of the displayed form, even if another tab changed.
    $lang=guest_language_code($_POST['lang']??null)
        ??guest_language_code($isDemo?null:($_COOKIE['hotel_guest_lang']??null))
        ??guest_language_code($_GET['lang']??null)
        ??guest_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE']??'');
    header('Content-Language: '.($lang==='zh'?'zh-CN':$lang));
    header('Cache-Control: private, no-store');
    header('Vary: Accept-Language, Cookie',false);
}else{
    $language=$_POST['lang']??$_GET['lang']??$_SESSION['lang']??'zh';
    $lang=in_array($language,['zh','ja','en'],true)?$language:'zh';
    $_SESSION['lang']=$lang;
}

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function query(string $sql, array $values = []): SQLite3Result {
    global $db;
    $stmt = $db->prepare($sql);
    foreach ($values as $key => $value) $stmt->bindValue(':' . $key, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT));
    return $stmt->execute();
}
function rows(string $sql, array $values = []): array {
    $result = query($sql, $values); $out = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) $out[] = $row;
    return $out;
}
function setting(string $key): string { return (string)(rows('SELECT value FROM settings WHERE key=:key', ['key'=>$key])[0]['value'] ?? ''); }
function hotel_setting(string $key): string { $map=['hotel_name'=>'name','hotel_address'=>'address','hotel_phone'=>'phone','hotel_map_url'=>'map_url','hotel_map_embed'=>'map_embed'];$column=$map[$key]??null;return $column?(string)(current_hotel()[$column]??''):setting($key); }
// Caller holds a write transaction, so simultaneous submissions cannot share a number.
function next_booking_reference(string $day): string {
    query('INSERT OR IGNORE INTO reference_counters(day,last_number) VALUES(:day,0)', ['day'=>$day]);
    query('UPDATE reference_counters SET last_number=last_number+1 WHERE day=:day', ['day'=>$day]);
    $number=(int)rows('SELECT last_number FROM reference_counters WHERE day=:day', ['day'=>$day])[0]['last_number'];
    return $day . '-' . str_pad((string)$number, 3, '0', STR_PAD_LEFT);
}
function csrf(): void {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) throw new RuntimeException(t('页面已失效，请刷新后重试。'));
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
function admin(): bool {
    if (empty($_SESSION['admin_id'])) return false;
    $user = rows('SELECT password_hash FROM admins WHERE id=:id', ['id'=>(int)$_SESSION['admin_id']])[0] ?? null;
    return $user && hash_equals($user['password_hash'], $_SESSION['auth_stamp'] ?? '');
}
function require_admin(): void { if (!admin()) { http_response_code(403); exit(t('请先登录。')); } }
function valid_password($password): bool {
    return is_string($password) && strlen($password) <= 1000 && preg_match('/\A[A-Za-z0-9]{6,}\z/', $password) === 1;
}
function input(array $data, string $key, int $limit = 300): string {
    $value = $data[$key] ?? '';
    if (!is_string($value) || mb_strlen(trim($value)) > $limit) throw new RuntimeException(t('输入内容过长或格式错误。'));
    return trim($value);
}
function dates(array $data): array {
    $out = [];
    foreach (['arrival','departure'] as $key) {
        $value = input($data, $key, 16);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) throw new RuntimeException(t('请选择完整的到达和离开时间。'));
        $out[] = $value;
    }
    if ($out[1] <= $out[0]) throw new RuntimeException(t('离开时间必须晚于到达时间。'));
    return $out;
}
function guest_values(array $data): array {
    $values=[];
    foreach (['name','nationality','address','contact'] as $key) {
        $values[$key]=input($data,$key);
        if ($values[$key]==='') throw new RuntimeException(t('请填写所有必填项。'));
    }
    $values['sex']=input($data,'sex',10);
    if (!in_array($values['sex'],['','male','female','other'],true)) throw new RuntimeException(t('输入内容过长或格式错误。'));
    $age=input($data,'age',3);
    if ($age!=='' && (!ctype_digit($age) || (int)$age>120)) throw new RuntimeException(t('年龄应为0到120。'));
    $values['age']=$age==='' ? null : (int)$age;
    $values['passport']=input($data,'passport',60);
    $values['resident']=isset($data['resident']) ? 1 : 0;
    $values['nationality']=normalize_nationality($values['nationality']);
    return $values;
}
function guest_count(array $data): int {
    $count = input($data, 'guest_count', 2);
    if (!preg_match('/\A(?:[1-9]|10)\z/', $count)) throw new RuntimeException(t('请选择1至10人的入住人数。'));
    return (int)$count;
}
function count_field($value = null): void {
    echo '<label class="field"><span>' . e(t('入住人数')) . ' <b>*</b></span><select name="guest_count" required><option value="">' . e(t('请选择')) . '</option>';
    for ($count = 1; $count <= 10; $count++) {
        echo '<option value="' . $count . '" ' . ((string)$value === (string)$count ? 'selected' : '') . '>' . $count . ' ' . e(t('人')) . '</option>';
    }
    echo '</select></label>';
}
function booking_guests(int $id): array { return rows('SELECT * FROM guests WHERE booking_id=:id ORDER BY id',['id'=>$id]); }
function t(string $key): string {
    global $lang;
    if(($local=guest_locale($key))!==null)return $local;
    if ($key === '地址') $key = '居住地址';
    static $translations = [
        '系统更新'=>['システム更新','System update'],
        '当前版本'=>['現在のバージョン','Current version'],
        '上传更新包'=>['更新パッケージをアップロード','Upload update package'],
        '校验并预览'=>['確認してプレビュー','Validate and preview'],
        '更新包版本'=>['更新パッケージのバージョン','Package version'],
        '程序文件'=>['プログラムファイル','Program files'],
        '确认安装'=>['インストールを確認','Install update'],
        '只上传可信来源提供的专用更新ZIP。安装前下载完整备份；程序更新不会修改登记数据、照片和酒店设置。'=>['信頼できる提供元の専用更新ZIPのみをアップロードしてください。更新前に完全バックアップをダウンロードしてください。プログラム更新で宿泊記録、写真、ホテル設定は変更されません。','Only upload dedicated update ZIPs from a trusted source. Download a full backup before updating; program updates do not modify registration data, photos, or hotel settings.'],
        '恢复密钥'=>['復旧キー','Recovery key'],
        '请在更新前复制保存恢复密钥。后台打不开时，可使用独立恢复入口恢复旧程序。'=>['更新前に復旧キーを保存してください。管理画面が開かない場合、独立した復旧画面から旧プログラムを復元できます。','Save the recovery key before updating. The independent recovery page can restore the old program if the admin page fails.'],
        '独立恢复入口'=>['独立した復旧画面','Independent recovery page'],
        '更新完成。'=>['更新が完了しました。','Update completed.'],
        '更新目录不可写，请检查服务器权限。'=>['更新フォルダーに書き込めません。権限を確認してください。','Update folder is not writable. Check permissions.'],
        '程序文件不可写，请检查服务器权限。'=>['プログラムファイルに書き込めません。権限を確認してください。','Program files are not writable. Check permissions.'],
        '更新包格式无效或文件校验失败。'=>['更新パッケージの形式が無効か、ファイルの検証に失敗しました。','Invalid update package format or file verification failed.'],
        '更新需要ZIP组件。'=>['更新にはZIP拡張が必要です。','The ZIP extension is required for updates.'],
        '检查更新'=>['更新を確認','Check for updates'],
        '发现新版本'=>['新しいバージョンがあります','New version available'],
        '没有可用的新版本。'=>['利用できる新しいバージョンはありません。','No newer version is available.'],
        '发布版本'=>['配信バージョン','Published version'],
        '最低PHP版本'=>['最低PHPバージョン','Minimum PHP version'],
        '下载并预览'=>['ダウンロードしてプレビュー','Download and preview'],
        '在线检查需要 PHP cURL，仍可手动上传 ZIP。'=>['オンライン更新にはPHPのcURL拡張が必要です。ZIPは手動でアップロードできます。','Online updates require PHP cURL. You can still upload the ZIP manually.'],
        '无法读取更新服务器，请检查发布文件或使用手动上传。'=>['更新サーバーに接続できません。配信ファイルを確認するか、手動アップロードをご利用ください。','Could not read the update server. Check the published files or upload the ZIP manually.'],
        '在线版本清单格式无效。'=>['配信バージョン情報の形式が無効です。','Invalid online release manifest.'],
        '请先重新检查更新。'=>['もう一度更新を確認してください。','Check for updates again first.'],
        '更新包上传失败，最大10MB。'=>['アップロードできませんでした。上限は10MBです。','Upload failed. Maximum update size is 10MB.'],
        '服务器PHP版本不满足更新要求。'=>['サーバーのPHPバージョンが要件を満たしていません。','Server PHP version does not meet update requirements.'],
        '不能安装更旧的版本。'=>['古いバージョンはインストールできません。','Older versions cannot be installed.'],
        '更新包缺少必要文件。'=>['必須ファイルが不足しています。','Required update files are missing.'],
        '更新包包含不兼容的程序文件。'=>['互換性のないプログラムが含まれています。','Package contains incompatible program files.'],
        '更新预览已过期，请重新上传。'=>['プレビューの期限が切れました。再度アップロードしてください。','Preview expired. Upload the package again.'],
        '系统正在处理其他请求，请稍后更新。'=>['処理中のリクエストがあります。しばらくしてから更新してください。','Other requests are being processed. Retry shortly.'],
        '自动恢复未完成，请使用独立恢复入口。'=>['自動復旧が完了しませんでした。独立した復旧画面を使用してください。','Automatic rollback was incomplete. Use the recovery page.'],
        'Google地图链接'=>['Googleマップのリンク','Google Maps link'],
        '地图嵌入代码'=>['地図の埋め込みコード','Map embed code'],
        '在Google地图中打开'=>['Googleマップで開く','Open in Google Maps'],
        '酒店信息'=>['ホテル情報','Hotel information'], '酒店地图'=>['ホテルの地図','Hotel map'],
        '请填写有效的Google地图链接或嵌入代码。'=>['有効なGoogleマップのリンクまたは埋め込みコードを入力してください。','Enter a valid Google Maps link or embed code.'],
        '在Google地图中找到酒店，点击分享→嵌入地图→复制HTML，粘贴到这里。也可以只粘贴嵌入链接。'=>['Googleマップでホテルを開き、共有→地図を埋め込む→HTMLをコピーし、ここに貼り付けてください。埋め込みリンクだけでも利用できます。','Find the hotel in Google Maps, select Share → Embed a map → Copy HTML, then paste it here. An embed URL is also accepted.'],
        '上传总大小超过服务器限制，请减少文件后重试。'=>['アップロード上限を超えています。ファイルを減らして再度お試しください。','The upload exceeds the server limit. Remove some files and retry.'],
        '请重新选择失败文件，或确认移除后再提交。'=>['失敗したファイルを選び直すか、削除を確認してから送信してください。','Reselect failed files or confirm their removal before submitting.'],
        '确认不上传此文件？'=>['このファイルをアップロードせずに削除しますか？','Remove this file without uploading it?'],
        '已选择 {count} 份，总大小 {size}；上限 {maxCount} 份／{maxSize}。'=>['選択済み {count} 件、合計 {size}；上限 {maxCount} 件／{maxSize}。','Selected {count} files, total {size}; limit {maxCount} files / {maxSize}.'],
        '文件数量或总大小超过上限，请减少文件。'=>['ファイル数または合計サイズが上限を超えています。','Too many files or total size is too large. Remove some files.'],
        '补传或替换文件'=>['ファイルの追加・差し替え','Add or replace files'],
        '补传文件'=>['ファイルを追加','Add files'],
        '替换文件'=>['ファイルを差し替え','Replace a file'],
        '替换时请选择一份文件；补传可选择多份。'=>['差し替えは1ファイル、追加は複数選択できます。','Select one file to replace; multiple files can be added.'],
        '文件已保存。'=>['ファイルを保存しました。','Files saved.'],
        '确认删除此文件？'=>['このファイルを削除しますか？','Delete this file?'],
        '自动备份'=>['自動バックアップ','Automatic backup'],
        '不自动备份'=>['自動バックアップしない','Off'],
        '每天'=>['毎日','Daily'], '每周'=>['毎週','Weekly'], '每月'=>['毎月','Monthly'],
        '保留份数'=>['保存する件数','Backups to keep'],
        '最近自动备份'=>['前回の自動バックアップ','Last automatic backup'],
        '尚未自动备份'=>['自動バックアップはまだありません','No automatic backup yet'],
        '自动备份失败，请检查服务器空间和权限。'=>['自動バックアップに失敗しました。空き容量と権限を確認してください。','Automatic backup failed. Check server space and permissions.'],
        '按日本时间，每个周期最多备份一次；后台访问或定时任务会执行到期备份。'=>['日本時間で各期間に1回バックアップします。管理画面のアクセスまたは定期実行で期限到来時に実行します。','One backup per period in Japan time. Admin visits or a scheduled task run backups when due.'],
        '下载'=>['ダウンロード','Download'],
        '居住地址'=>['現住所','Residential address'],
        '日本国籍无需上传护照。'=>['日本国籍の方はパスポートのアップロードは不要です。','Japanese nationals do not need to upload a passport.'],
        '只需填写代表者资料。日本国籍无需上传护照，其他入住人可在下方上传护照照片或PDF。带 * 的为必填项。'=>['代表者の情報を入力してください。日本国籍の方はパスポート不要です。その他の宿泊者は下の欄から旅券写真またはPDFをアップロードできます。* は必須項目です。','Enter only the representative’s details. Japanese nationals do not need to upload a passport; other guests can upload passport photos or PDFs below. Fields marked * are required.'],
        '仅显示今天及之后到达的记录。'=>['本日以降に到着する記録のみ表示しています。','Only arrivals today or later are shown.'],
        '排序方式'=>['並び順','Sort order'],
        '最新登记'=>['登録が新しい順','Latest registration'],
        '到达时间（由早到晚）'=>['到着日時（早い順）','Arrival (earliest first)'],
        '放大查看'=>['拡大表示','View larger'],
        '关闭'=>['閉じる','Close'],
        '入住人数'=>['宿泊人数','Number of guests'],
        '人'=>['名','guests'],
        '请选择1至10人的入住人数。'=>['宿泊人数を1〜10名から選択してください。','Select between 1 and 10 guests.'],
        '可一次选择多份文件。图片自动压缩至2MB以内并显示预览，PDF最大10MB。'=>['複数ファイルを選択できます。画像は2MB以内に自動圧縮してプレビューを表示します。PDFは10MB以内です。','Select multiple files. Images are automatically compressed below 2MB with previews. PDFs can be up to 10MB.'],
        '图片最大2MB，PDF最大10MB。'=>['画像は2MB以内、PDFは10MB以内です。','Images must be within 2MB; PDFs within 10MB.'],
        '正在处理图片…'=>['画像を処理しています…','Preparing images…'],
        '文件已准备好。'=>['ファイルの準備ができました。','Files are ready.'],
        '图片处理失败，请换成JPG、PNG或WEBP。'=>['画像を処理できません。JPG、PNG、WEBPをご利用ください。','Could not process this image. Use JPG, PNG or WEBP.'],
        '已压缩'=>['圧縮済み','Compressed'],
        '仅支持JPG、PNG、WEBP或PDF。'=>['JPG、PNG、WEBP、PDFのみ対応しています。','Only JPG, PNG, WEBP and PDF are supported.'],
        '代表者资料'=>['代表者情報','Representative details'],
        '只需填写代表者资料，并上传所有入住人的护照照片或PDF。带 * 的为必填项。'=>['代表者の情報を入力し、宿泊者全員の旅券写真またはPDFをアップロードしてください。* は必須項目です。','Enter only the representative’s details and upload passport photos or PDFs for all guests. Fields marked * are required.'],
        '所有入住人的护照文件'=>['宿泊者全員の旅券ファイル','Passport files for all guests'],
        '代表者和同行人的文件可一次选择上传，无需填写同行人资料。单个文件最大10MB。'=>['代表者と同行者のファイルをまとめて選択できます。同行者の入力は不要です。各ファイル10MB以内です。','Select files for the representative and accompanying guests together. No accompanying guest form is needed. Maximum 10MB per file.'],
        '入住登记'=>['宿泊者登録','Guest registration'], '后台管理'=>['管理画面','Administration'],
        '酒店设置'=>['ホテル設定','Hotel settings'], '酒店名称'=>['ホテル名','Hotel name'], '酒店地址'=>['ホテル住所','Hotel address'], '酒店电话'=>['ホテル電話番号','Hotel phone'],
        '登记记录'=>['登録記録','Records'], '已删除记录'=>['削除済み記録','Deleted records'], '备份'=>['バックアップ','Backup'], '完整备份'=>['完全バックアップ','Full backup'], '下载完整备份'=>['完全バックアップをダウンロード','Download full backup'],
        '备份包含数据库、酒店设置、管理员和全部上传文件。'=>['データベース、ホテル設定、管理者情報、アップロード済みファイルを含みます。','Includes the database, hotel settings, administrator accounts, and all uploaded files.'],
        '姓名'=>['氏名','Full name'], '性别'=>['性別','Sex'], '请选择'=>['選択してください','Please select'], '男'=>['男性','Male'], '女'=>['女性','Female'], '其他'=>['その他','Other'], '国籍'=>['国籍','Nationality'], '护照号码'=>['旅券番号','Passport number'],
        '请输入国籍'=>['国籍を入力してください','Enter nationality'],
        '登记内容和护照文件仅暂存在当前浏览器，24小时后失效。刷新页面可恢复。'=>['入力内容と旅券ファイルはこのブラウザー内に一時保存されます。24時間後に無効となり、更新後に復元できます。','Your form and passport files are stored temporarily in this browser. They expire after 24 hours and can be restored after a refresh.'],
        '清除暂存'=>['一時保存を削除','Clear saved draft'],
        '已自动暂存。'=>['自動保存しました。','Draft saved.'],
        '已恢复上次未完成的登记。'=>['前回の未完了の登録を復元しました。','The previous unfinished registration was restored.'],
        '暂存失败，请检查浏览器存储空间。'=>['一時保存できませんでした。ブラウザーの保存容量をご確認ください。','Could not save this draft. Check browser storage availability.'],
        '已清除暂存。'=>['一時保存を削除しました。','Saved draft cleared.'],
        '确定清除当前浏览器中暂存的登记内容和文件吗？'=>['このブラウザーに保存された登録内容とファイルを削除しますか？','Clear the saved registration and files from this browser?'],
        '地址'=>['住所','Address'], '联系方式'=>['連絡先','Contact'], '电话或邮箱'=>['電話またはメール','Phone or email'], '年龄'=>['年齢','Age'],
        '在日本有住所'=>['日本国内に住所がある','I have an address in Japan'], '护照照片或PDF'=>['旅券写真またはPDF','Passport photo or PDF'],
        '可选择常见国籍，也可直接填写。'=>['一覧から選択、または直接入力できます。','Choose a suggestion or enter a nationality.'],
        '请登记每位入住客人。带 * 的为必填项。'=>['宿泊者全員を登録してください。* は必須項目です。','Please register every guest. Fields marked * are required.'],
        '文件选填；无日本住所的外国旅客请提供护照资料。单个文件最大10MB。'=>['日本国内に住所のない外国人のお客様は旅券情報をご提供ください。ファイルは各10MB以内です。','For foreign visitors without an address in Japan, please provide passport details. Maximum 10MB per file.'],
        '到达时间'=>['到着日時','Arrival'], '离开时间'=>['出発日時','Departure'], '房间号'=>['部屋番号','Room'], '备注'=>['備考','Notes'], '住宿信息'=>['宿泊情報','Stay details'], '客人'=>['宿泊者','Guest'], '添加客人'=>['宿泊者を追加','Add guest'], '移除'=>['削除','Remove'], '提交登记'=>['登録を送信','Submit registration'],
        '提交中…'=>['送信中…','Submitting…'], '登记成功'=>['登録完了','Registration complete'], '登记编号'=>['登録番号','Reference'], '感谢您的配合，信息已保存。'=>['ご協力ありがとうございます。情報を保存しました。','Thank you. Your details have been saved.'], '继续登记'=>['新しく登録','New registration'],
        '管理员登录'=>['管理者ログイン','Administrator login'], '首次设置'=>['初期設定','Initial setup'], '创建管理员'=>['管理者を作成','Create administrator'], '账号'=>['ユーザー名','Username'], '密码'=>['パスワード','Password'], '确认密码'=>['パスワード（確認）','Confirm password'], '登录'=>['ログイン','Log in'], '退出登录'=>['ログアウト','Log out'],
        '请设置管理员用户名和密码。密码至少6位，仅限数字和英文字母。'=>['管理者のユーザー名とパスワードを設定してください。パスワードは半角英数字で6文字以上です。','Choose an administrator username and a password of at least six letters or digits.'],
        '请输入用户名。'=>['ユーザー名を入力してください。','Enter a username.'],
        '管理员已设置，请登录。'=>['初期設定は完了しています。ログインしてください。','An administrator already exists. Please log in.'],
        '账号或密码不正确。'=>['ユーザー名またはパスワードが正しくありません。','Incorrect username or password.'], '请稍后再试。'=>['しばらくしてから再度お試しください。','Please try again later.'], '密码至少6位，仅限数字和英文字母，且两次输入一致。'=>['パスワードは英数字6文字以上で、確認欄と一致させてください。','Passwords must match and use at least 6 letters or digits.'],
        '保存'=>['保存','Save'], '取消'=>['キャンセル','Cancel'], '设置已保存。'=>['設定を保存しました。','Settings saved.'], '记录已保存。'=>['記録を保存しました。','Record saved.'],
        '酒店管理'=>['ホテル管理','Hotel management'], '选择酒店'=>['ホテルを選択','Select hotel'], '添加酒店'=>['ホテルを追加','Add hotel'], '链接名称'=>['リンク名','Link name'], '查看登记记录'=>['登録記録を見る','View registrations'], '打开入住登记页面'=>['宿泊登録ページを開く','Open guest registration page'], '复制链接'=>['リンクをコピー','Copy link'], '已复制'=>['コピーしました','Copied'], '固定登记链接'=>['固定の登録リンク','Permanent registration link'], '原链接'=>['従来のリンク','Original link'], '默认酒店（沿用原链接）'=>['デフォルトのホテル（従来のリンク）','Default hotel (keeps existing link)'], '此酒店继续使用原登记链接。'=>['このホテルは従来の登録リンクを引き続き使用します。','This hotel keeps its existing registration link.'], '创建后不可修改，避免旧登记链接失效。'=>['登録リンク切れを防ぐため、作成後は変更できません。','The link cannot be changed after creation, to avoid breaking existing links.'], '酒店名称不能为空。'=>['ホテル名を入力してください。','Hotel name cannot be empty.'], '酒店名称和链接名称不能为空，链接名称请用英文小写、数字和短横线。'=>['ホテル名とリンク名を入力してください。リンク名は英小文字・数字・ハイフンを使用してください。','Enter a hotel name and link name. Use lowercase letters, numbers and hyphens for the link name.'], '可使用同一管理员账号管理多家酒店。每家酒店有独立登记链接、资料和照片目录。'=>['同じ管理者アカウントで複数のホテルを管理できます。ホテルごとに登録リンク、情報、写真フォルダーが分かれます。','Use one administrator account for multiple hotels. Each hotel has its own registration link, details and photo folder.'], '链接名称请用英文小写、数字和短横线，例如 kuramae；链接：'=>['リンク名は英小文字・数字・ハイフン（例：kuramae）を使用してください。リンク：','Use lowercase letters, numbers and hyphens, for example kuramae. Link:'],
        '营业中'=>['営業中','Active'], '已停用'=>['停止中','Inactive'], '登记链接已暂停'=>['登録リンクは停止中です','Registration link is paused'], '停用酒店'=>['ホテルを停止','Deactivate hotel'], '重新启用'=>['ホテルを再開','Reactivate hotel'], '删除酒店'=>['ホテルを削除','Delete hotel'], '停用后该登记链接将无法提交新登记，记录和照片保留。'=>['停止すると新しい登録を受け付けなくなります。記録と写真は保持されます。','Deactivating disables new registrations but keeps existing records and photos.'], '重新开放此酒店的登记链接？'=>['このホテルの登録リンクを再開しますか？','Reopen this hotel’s registration link?'], '删除后无法恢复。仅无登记记录的酒店可以删除。确认删除？'=>['削除後は元に戻せません。登録記録がないホテルのみ削除できます。削除しますか？','This cannot be undone. Only hotels with no registrations can be deleted. Delete this hotel?'], '此酒店已有登记记录，不能删除；请停用以保留历史记录。'=>['登録記録があるため削除できません。履歴を残すにはホテルを停止してください。','This hotel has registrations and cannot be deleted. Deactivate it to retain the history.'], '酒店已停用，记录和照片仍保留。'=>['ホテルを停止しました。記録と写真は保持されています。','Hotel deactivated. Records and photos are retained.'], '酒店登记已重新开放。'=>['ホテルの登録を再開しました。','Hotel registration reopened.'], '酒店已删除。'=>['ホテルを削除しました。','Hotel deleted.'], '默认酒店不能删除，以免原登记链接指向其他酒店；可以停用。'=>['従来の登録リンクを別のホテルに向けないため、デフォルトのホテルは削除できません。停止は可能です。','The default hotel cannot be deleted because that could redirect its original link; it can be deactivated.'],
        '搜索姓名、护照、联系方式或登记编号'=>['氏名・旅券番号・連絡先・登録番号を検索','Search name, passport, contact or reference'], '搜索'=>['検索','Search'], '入住日期'=>['宿泊日','Stay date'], '导出CSV'=>['CSV出力','Export CSV'], '没有符合条件的记录。'=>['該当する記録はありません。','No matching records.'], '编辑'=>['編集','Edit'], '删除'=>['削除','Delete'], '恢复'=>['復元','Restore'], '彻底删除'=>['完全に削除','Delete permanently'], '确认删除？可以在已删除记录中恢复。'=>['削除しますか？削除済み記録から復元できます。','Delete this record? You can restore it from deleted records.'], '确认彻底删除记录和文件？无法恢复。'=>['記録とファイルを完全に削除しますか？元に戻せません。','Permanently delete this record and its files? This cannot be undone.'], '操作完成。'=>['操作が完了しました。','Action completed.'],
        '上一页'=>['前へ','Previous'], '下一页'=>['次へ','Next'], '条记录'=>['件','records'], '未填写'=>['未入力','Not provided'], '上传文件'=>['アップロードファイル','Uploaded files'],
        '修改密码'=>['パスワード変更','Change password'], '当前密码'=>['現在のパスワード','Current password'], '新密码'=>['新しいパスワード','New password'], '密码已更新。'=>['パスワードを更新しました。','Password updated.'],
        '页面已失效，请刷新后重试。'=>['ページを更新して再度お試しください。','Refresh the page and try again.'], '请先登录。'=>['ログインしてください。','Please log in first.'], '输入内容过长或格式错误。'=>['入力が長すぎるか、形式が正しくありません。','Input is too long or invalid.'], '请选择完整的到达和离开时间。'=>['到着と出発の日時を入力してください。','Enter valid arrival and departure dates and times.'], '离开时间必须晚于到达时间。'=>['出発日時は到着日時より後にしてください。','Departure must be later than arrival.'], '请填写所有必填项。'=>['必須項目を入力してください。','Complete all required fields.'], '年龄应为0到120。'=>['年齢は0〜120で入力してください。','Age must be between 0 and 120.'], '文件仅支持JPG、PNG、WEBP或PDF，单个最大10MB。'=>['JPG、PNG、WEBP、PDFのみ、各10MB以内です。','Use JPG, PNG, WEBP or PDF, up to 10MB per file.'], '上传失败，请重新选择文件。'=>['アップロードに失敗しました。ファイルを選び直してください。','Upload failed. Please select the file again.'], '保存失败，请稍后重试。'=>['保存できませんでした。再度お試しください。','Could not save. Please try again later.'], '网络错误，请重试。'=>['通信エラーです。再度お試しください。','Network error. Please try again.'],
    ];
    $translations['酒店管理系统']=['宿泊施設管理システム','Hotel Management System'];
    $translations['系统名称']=['システム名','System name'];
    $translations['后台页眉显示名称；不影响客人看到的酒店名称。']=['管理画面の見出しに表示します。宿泊者向けのホテル名には影響しません。','Shown in the admin header; guest-facing hotel names remain unchanged.'];
    $translations['系统名称已保存。']=['システム名を保存しました。','System name saved.'];
    $translations['系统名称不能为空。']=['システム名を入力してください。','System name cannot be empty.'];
    $translations['尚未添加酒店。请先添加第一家酒店；它将使用原登记链接。']=['ホテルがまだ登録されていません。最初のホテルを追加してください。従来の登録リンクが使われます。','No hotels yet. Add your first hotel; it will use the original registration link.'];
    $translations['草稿隐私提醒：护照文件会暂存在当前浏览器最多24小时。请勿在公共或共享电脑上使用；离开前请清除暂存。']=['下書きには旅券ファイルが含まれ、現在のブラウザーに最大24時間保存されます。共有端末では使用せず、離れる前に下書きを削除してください。','Drafts include passport files and remain in this browser for up to 24 hours. Do not use shared computers; clear the saved draft before leaving.'];
    $translations['完整备份 ZIP 未加密，包含登记资料和护照文件。请保存在非公开、安全的位置；恢复演练请使用独立测试副本。']=['完全バックアップZIPは暗号化されておらず、登録情報と旅券ファイルを含みます。非公開の安全な場所に保管し、復元テストは別の検証環境で行ってください。','Full backup ZIPs are not encrypted and contain registration data and passport files. Store them securely outside public folders; test restores only in a separate copy.'];
    $translations['无人访问时，后台的备份设置不会自行运行；请在 Sakura 设置定时任务，每天调用 maintenance.php。']=['アクセスがない場合、管理画面の設定だけではバックアップは実行されません。SakuraのCRONで毎日maintenance.phpを実行してください。','Without visits, the setting alone will not run backups. Configure Sakura CRON to call maintenance.php daily.'];
    $translations['自动备份按份数保留，不按容量限制；护照文件较多时请留意服务器空间。']=['自動バックアップは容量ではなく件数で保持します。旅券ファイルが多い場合はサーバー容量にご注意ください。','Automatic backups are retained by count, not total size. Monitor server storage when many passport files are kept.'];
    $translations['关键词使用包含匹配；记录量很大时搜索可能变慢。']=['キーワード検索は部分一致です。記録が増えると検索が遅くなる場合があります。','Keyword search uses substring matching and may slow down as records grow.'];
    $translations['外部系统对接']=['外部システム連携','External system integration'];
    $translations['GET API 仅返回记录事实；新安装保持关闭。测试事件只有管理员主动触发时才会投递。']=['GET APIは記録された事実のみを返します。新規インストールでは無効です。テストイベントは管理者が明示的に実行した場合のみ送信されます。','The GET API returns registration facts only and is disabled on a new install. Test events are sent only when an administrator explicitly triggers them.'];
    $translations['启用只读 API']=['読み取り専用APIを有効化','Enable read-only API'];
    $translations['启用 Webhook']=['Webhookを有効化','Enable webhook'];
    $translations['Webhook HTTPS URL']=['Webhook HTTPS URL','Webhook HTTPS URL'];
    $translations['保存']=['保存','Save'];
    $translations['创建 API Token']=['API Tokenを作成','Create API token'];
    $translations['请选择酒店。']=['ホテルを選択してください。','Select a hotel.'];
    $translations['生成 Token']=['Tokenを生成','Generate token'];
    $translations['生成/轮换 Webhook Secret']=['Webhook Secretを生成／更新','Generate or rotate webhook secret'];
    $translations['Token']=['Token','Tokens'];
    $translations['已撤销']=['取消済み','Revoked'];
    $translations['有效']=['有効','Active'];
    $translations['撤销']=['取消','Revoke'];
    $translations['待投递事件']=['配信待ちイベント','Pending events'];
    $translations['次数']=['回','attempts'];
    $translations['错误']=['エラー','error'];
    $translations['手动重发']=['手動で再送','Retry now'];
    $translations['仅显示一次']=['一度だけ表示','shown once'];
    return $lang === 'zh' ? $key : ($translations[$key][$lang === 'ja' ? 0 : 1] ?? $key);
}
function head(string $title, bool $backend=false): void {
    global $lang;
    $name=$backend?(setting('system_name')?:t('酒店管理系统')):hotel_setting('hotel_name');
    echo '<!doctype html><html lang="'.e($lang==='zh'?'zh-CN':$lang).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e(($name?$name.' | ':'').t($title)).'</title><link rel="stylesheet" href="assets/app.css?v='.e(APP_VERSION).'"><link rel="stylesheet" href="assets/desk.css?v='.e(APP_VERSION).'"></head><body class="'.($backend?'back-office':'guest-site').'"><main class="shell"><header class="top"><div><div class="eyebrow">HOTEL / V3</div><div class="brand">'.e($name?:t('入住登记')).'</div></div><nav class="languages">';
    foreach ($backend?['zh'=>'中文','ja'=>'日本語','en'=>'EN']:['zh'=>'简中','zh-TW'=>'繁中','ja'=>'日本語','en'=>'EN','ko'=>'한국어'] as $code=>$label) {
        $params=$_GET; unset($params['logout'],$params['export'],$params['download_backup'],$params['auto_download'],$params['xlsx'],$params['format']); $params['lang']=$code;
        echo '<a class="'.($lang===$code?'active':'').'" href="?'.e(http_build_query($params)).'">'.e($label).'</a>';
    }
    echo '</nav></header>';
}
function admin_nav(string $current): void {
    $links=[
        'records'=>[t('登记记录'),desk_text('登记','登録','Records'),'M9 5H6a2 2 0 0 0-2 2v13a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V7a2 2 0 0 0-2-2h-3 M9 3h6v4H9z M8 12h8 M8 16h5'],
        'roster'=>[rt('住宿者名簿'),desk_text('名簿','名簿','Roster'),'M5 3h14v18H5z M3 8h4 M3 16h4 M14 8a2 2 0 1 1-4 0 2 2 0 1 1 4 0 M9 16a3 3 0 0 1 6 0'],
        'hotels'=>[t('酒店管理'),desk_text('酒店','施設','Hotels'),'M3 21h18 M5 21V4h14v17 M9 8h1 M14 8h1 M9 12h1 M14 12h1 M10 21v-5h4v5'],
        'settings'=>[desk_text('系统设置','システム設定','System settings'),desk_text('设置','設定','Settings'),'M3 6h4 M11 6h10 M7 6a2 2 0 1 0 4 0 2 2 0 1 0-4 0 M3 12h10 M17 12h4 M13 12a2 2 0 1 0 4 0 2 2 0 1 0-4 0 M3 18h4 M11 18h10 M7 18a2 2 0 1 0 4 0 2 2 0 1 0-4 0'],
    ];
    if(!hotels())unset($links['records'],$links['roster']);
    $tab=match($current){'edit','deleted'=>'records',default=>isset($links[$current])?$current:'settings'};
    echo '<nav class="toolbar admin-toolbar" aria-label="'.e(t('后台管理')).'">';
    foreach($links as $key=>[$label,$short,$icon]){
        $url=$key==='roster'?'roster_export.php':'admin.php?view='.$key;
        if(in_array($key,['records','roster'],true)&&!empty($_SESSION['admin_hotel_id'])){
            $url.=(str_contains($url,'?')?'&':'?').'hotel_id='.(int)$_SESSION['admin_hotel_id'];
        }
        echo '<a class="button secondary" href="'.e($url).'" aria-label="'.e($label).'"'.($tab===$key?' aria-current="page"':'').'>';
        echo '<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icon.'"/></svg>';
        echo '<span class="long-label">'.e($label).'</span><span class="short-label">'.e($short).'</span></a>';
    }
    echo '</nav>';
    if($tab==='settings'&&$current!=='settings')echo '<p><a href="admin.php?view=settings">‹ '.e($links['settings'][0]).'</a></p>';
}
function foot(bool $showHotel=true, bool $showMap=true, bool $showAddress=true): void { if($showHotel)hotel_contact_footer($showMap,$showAddress);echo '<footer>Hotel registration · v'.e(APP_VERSION).'</footer></main></body></html>'; }
function field(string $label,string $name,string $value='',string $type='text',bool $required=false): void {
    if($label==='国籍')$value=nationality_label($value);
    echo '<label class="field"><span>'.e(t($label)).($required?' <b>*</b>':'').'</span><input type="'.e($type).'" name="'.e($name).'" value="'.e($value).'" '.($required?'required':'').' maxlength="'.($name==='hotel_name'?'100':'300').'"></label>';
}
function notice(string $message, bool $error=false): void { if($message!=='') echo '<div class="notice '.($error?'error':'').'">'.e($message).'</div>'; }