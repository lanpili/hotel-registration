<?php
declare(strict_types=1);

const SANDBOX_ROOT = __DIR__.'/private/sandbox';

function sandbox_text(string $zh,string $ja,string $en): string {
    global $lang;
    return match($lang){'ja'=>$ja,'en'=>$en,default=>$zh};
}

function sandbox_remove(string $path): void {
    if(is_link($path)||!is_dir($path)){
        if(!unlink($path))throw new RuntimeException('Sandbox cleanup failed');
        return;
    }
    foreach(new FilesystemIterator($path) as $entry)sandbox_remove($entry->getPathname());
    if(!rmdir($path))throw new RuntimeException('Sandbox cleanup failed');
}

// Stable lock outside disposable directories. Hold through the whole guest
// request, including SQLite commits, so cleanup cannot race a reopen/mkdir.
function sandbox_lock(): void {
    static $lock;
    if($lock)return;
    if(is_link(SANDBOX_ROOT))throw new RuntimeException('Invalid sandbox directory');
    if(!is_dir(SANDBOX_ROOT)&&!@mkdir(SANDBOX_ROOT,0700)&&!is_dir(SANDBOX_ROOT))throw new RuntimeException('Sandbox unavailable');
    $handle=fopen(SANDBOX_ROOT.'/.lock','c');
    if(!$handle||!flock($handle,LOCK_EX))throw new RuntimeException('Sandbox unavailable');
    $lock=$handle;
    foreach(sandbox_dirs() as $dir){
        if(!is_file($dir.'/expires')||(int)file_get_contents($dir.'/expires')<=time())sandbox_remove($dir);
    }
}

function sandbox_dirs(): iterable {
    foreach(new FilesystemIterator(SANDBOX_ROOT) as $item){
        if(!$item->isLink()&&$item->isDir()&&invitation_token_validity($item->getFilename()))yield $item->getFilename()=>$item->getPathname();
    }
}

function sandbox_invalid(): never {
    require_once __DIR__.'/languages.php';
    $language=guest_language_code($_POST['lang']??null)??guest_language_code($_GET['lang']??null)
        ??guest_browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE']??'');
    $message=match($language){
        'ja'=>'テスト用リンクは無効です。','ko'=>'테스트 링크가 유효하지 않습니다.',
        'zh'=>'测试链接已失效。','zh-TW'=>'測試連結已失效。',default=>'This test link is unavailable.'};
    http_response_code(410);
    header('Content-Language: '.($language==='zh'?'zh-CN':$language));
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok'=>false,'error'=>$message],JSON_UNESCAPED_UNICODE));
    }
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

function sandbox_guest_dir(string $entry): string {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $token=$_GET['demo']??$_POST['demo']??null;
    if(!isset($_GET['demo'])&&!in_array($entry,['submit.php','submit'],true))sandbox_invalid();
    if(!is_string($token)||!invitation_token_validity($token)||$_FILES||
       isset($_POST['demo'])&&$_POST['demo']!==$token||
       array_intersect(['r','hotel_id','hotel'],array_keys($_GET))||isset($_POST['r'])||isset($_POST['hotel_id']))sandbox_invalid();
    sandbox_lock();
    $dir=SANDBOX_ROOT.'/'.$token;
    if(is_link($dir)||!is_file($dir.'/hotel.sqlite')||is_link($dir.'/hotel.sqlite'))sandbox_invalid();
    return $dir;
}

function sandbox_person(int $index): array {
    return ['passport_mode'=>'domestic','name'=>'Demo '.($index+1),'nationality'=>'Japan','sex'=>'other',
        'age'=>'30','address'=>'Demo City','contact'=>'demo@example.invalid','previous_place'=>'Demo A','next_place'=>'Demo B'];
}

function sandbox_stay(): array {
    [$start,$end]=dates(['arrival'=>input($_POST,'arrival',10).'T16:00','departure'=>input($_POST,'departure',10).'T11:00']);
    $count=filter_var($_POST['guest_count']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
    if(!$count)throw new RuntimeException(t('输入内容过长或格式错误。'));
    return [substr($start,0,10),substr($end,0,10),$count];
}

function sandbox_exec(SQLite3 $copy,string $sql,array $params): void {
    $stmt=$copy->prepare($sql);
    foreach($params as $i=>$value)$stmt->bindValue($i+1,$value,is_int($value)?SQLITE3_INTEGER:SQLITE3_TEXT);
    $stmt->execute();
}

function sandbox_create(): void {
    $hotel=rows('SELECT id,name,slug,address,phone,map_url,map_embed FROM hotels WHERE id=:id',['id'=>(int)($_POST['hotel_id']??0)])[0]??null;
    if(!$hotel)throw new RuntimeException(t('请填写所有必填项。'));
    $stay=sandbox_stay();
    $token=rtrim(strtr(base64_encode(random_bytes(12)),'+/','-_'),'=');
    $dir=SANDBOX_ROOT.'/'.$token;
    $expires=time()+86400;
    if(!mkdir($dir,0700))throw new RuntimeException('Sandbox unavailable');
    try{
        $copy=new SQLite3($dir.'/hotel.sqlite');
        $copy->enableExceptions(true);
        // DDL only. Never copy a live database, credentials, guest or delivery rows.
        foreach(rows("SELECT sql FROM sqlite_master WHERE type='table' AND name IN ('app_meta','settings','hotels','bookings','guests','files','reference_counters','invitations')") as $row)$copy->exec($row['sql']);
        sandbox_exec($copy,"INSERT INTO app_meta VALUES('application',?),('schema_version',?)",[APP_APPLICATION,APP_SCHEMA_VERSION]);
        sandbox_exec($copy,"INSERT INTO settings VALUES('default_hotel_id',?)",[$hotel['id']]);
        sandbox_exec($copy,"INSERT INTO hotels(id,name,slug,address,phone,map_url,map_embed,folder_key,created_at) VALUES(?,?,?,?,?,?,?,'demo','')",array_values($hotel));
        sandbox_exec($copy,"INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at) VALUES(?,'demo','demo',?,?,?,?,?)",[$hotel['id'],$token,...$stay,$expires]);
        $copy->close();
        if(!file_put_contents($dir.'/expires',(string)$expires))throw new RuntimeException('Sandbox unavailable');
    }catch(Throwable $e){sandbox_remove($dir);throw $e;}
}

function sandbox_admin(string $action): void {
    sandbox_lock();
    if($action==='sandbox_create'){sandbox_create();return;}
    if($action==='sandbox_cleanup'){
        foreach(sandbox_dirs() as $dir)sandbox_remove($dir);
        return;
    }
    $token=input($_POST,'token',16);
    $dir=SANDBOX_ROOT.'/'.$token;
    if(!invitation_token_validity($token)||is_link($dir)||!is_file($dir.'/hotel.sqlite'))throw new RuntimeException(t('页面已失效，请刷新后重试。'));
    $copy=new SQLite3($dir.'/hotel.sqlite',SQLITE3_OPEN_READWRITE);
    $copy->enableExceptions(true);
    if($action==='sandbox_cancel')$copy->exec("UPDATE invitations SET status='cancelled', revision=revision+1");
    elseif($action==='sandbox_reschedule'){
        $stay=sandbox_stay();
        if($stay[2]<(int)$copy->querySingle('SELECT sum(guest_count) FROM bookings'))throw new RuntimeException(t('输入内容过长或格式错误。'));
        sandbox_exec($copy,"UPDATE invitations SET arrival=?,departure=?,guest_count=?,revision=revision+1 WHERE status='active'",$stay);
    }else throw new RuntimeException(t('输入内容过长或格式错误。'));
    $copy->close();
}