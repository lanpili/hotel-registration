<?php
declare(strict_types=1);
function hx_active_hotels(): array {
    return array_column(array_filter(hotels(),static fn($hotel)=>(int)$hotel['active']===1),'name','id');
}

function hx_validate_mapping(array $input,array $properties): array {
    $active=hx_active_hotels();
    $map=[];
    foreach ($input as $id=>$hotel) {
        if ($hotel==='') continue;
        if (!isset($properties[$id]) || !(is_int($hotel)||is_string($hotel)) || !isset($active[$hotel]))
            throw new RuntimeException('hostex_mapping');
        $map[$id]=(int)$hotel;
    }
    return $map;
}

// Admin authentication and CSRF are enforced by admin.php before dispatch.
function hostex_admin(string $action): void {
    unset($_SESSION['hx_error']);
    try { hx_admin_action($action); }
    catch (Throwable $e) {
        // Retain only fixed local messages, never the remote response or exception text.
        $_SESSION['hx_error']=hx_failure($e->getMessage());
        throw $e;
    }
}

function hx_admin_action(string $action): void {
    if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) throw new RuntimeException('hostex_https');
    if ($action==='hostex_sync_now') {
        if (!hx_config()['enabled']) throw new RuntimeException('hostex_disabled');
        hx_manual_sync();
        return;
    }
    if ($action==='hostex_test') {
        $token=trim($_POST['token']??'');
        hx_properties($token!==''?$token:hx_config()['token'],true);
        $_SESSION['hx_test_ok']=true;
        return;
    }
    $lock=@fopen(hx_dir(true).'/admin.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('hostex_busy');
    try {
        $c=hx_config();
        if ($c['direct']) {
            if ($action!=='hostex_disable') throw new RuntimeException('hostex_disable_first');
            $c['direct']=false;
            hx_store($c);
            return;
        }
        if ($action==='hostex_disable') {
            // Fail closed locally even if Hostex is unavailable. Retain ID to retry deletion.
            $c['enabled']=false;
            $c['secret']='';
            hx_store($c);
            if ($c['webhook_id']) hx_api('DELETE','webhooks/'.$c['webhook_id']);
            $c['webhook_id']=0;
            hx_store($c);
            return;
        }
        if ($c['enabled'] || $c['webhook_id']) throw new RuntimeException('hostex_disable_first');
        switch ($action) {
            case 'hostex_save':
                $c['base_url']=hx_base_url(trim($_POST['base_url']??''));
                $token=trim($_POST['token']??'');
                if ($token!=='' && $token!==$c['token']) {
                    $c['mapping']=[];
                    $c['token']=$token;
                }
                $c['properties']=hx_properties($c['token']);
                $c['mapping']=array_intersect_key($c['mapping'],$c['properties']);
                break;
            case 'hostex_map':
                $c['mapping']=hx_validate_mapping($_POST['mapping'],$c['properties']);
                break;
            case 'hostex_direct':
                if (!$c['mapping']) throw new RuntimeException('hostex_empty');
                $c['base_url']=hx_base_url($c['base_url']);
                $c['properties']=hx_properties($c['token']);
                if (!hx_validate_mapping($c['mapping'],$c['properties'])) throw new RuntimeException('hostex_empty');
                $c['direct']=true;
                break;
            case 'hostex_enable':
                if (!hx_validate_mapping($c['mapping'],$c['properties'])) throw new RuntimeException('hostex_empty');
                $url=hx_base_url($c['base_url']).'hostex_webhook.php';
                $hook=hx_api('POST','webhooks',['url'=>$url,'events'=>['reservation_created','reservation_updated','reservation_cancelled']]);
                $id=$hook['id']??null;
                if (!is_int($id) || $id<1) throw new RuntimeException('hostex_webhook');
                try {
                    if (!is_string($hook['secret_token']??null) || $hook['secret_token']==='') throw new RuntimeException('hostex_secret');
                    $c['secret']=$hook['secret_token'];
                    $c['webhook_id']=$id;
                    $c['enabled']=true;
                    hx_store($c);
                } catch (Throwable $e) {
                    hx_api('DELETE','webhooks/'.$id);
                    throw $e;
                }
                return;
            default: throw new RuntimeException('hostex_action');
        }
        hx_store($c);
    } finally { fclose($lock); }
}

// Suggest only the HTTPS virtual host; saving still requires explicit confirmation.
function hx_suggest_url(): string {
    if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) return '';
    $host=strtolower($_SERVER['SERVER_NAME']??'');
    $authority=strtolower($_SERVER['HTTP_HOST']??$host);
    $script=$_SERVER['SCRIPT_NAME']??'/admin.php';
    if (!preg_match('/\A[a-z0-9.-]+\z/',$host) || !in_array($authority,[$host,$host.':443'],true)
        || !str_starts_with($script,'/') || !str_ends_with($script,'/admin.php')) return '';
    try { return hx_base_url('https://'.$host.substr($script,0,-strlen('admin.php'))); }
    catch (RuntimeException) { return ''; }
}

function hx_failure(string $code): array {
    if (preg_match('/\A(?:hostex_)?http_5\d\d\z/',$code))
        return ['Hostex 服务异常，请稍后重试。','Hostex サービスエラー。後で再試行してください。','Hostex service error. Retry later.'];
    return match ($code) {
        'hostex_http_400','http_400'=>['请求被拒绝 (400)，请检查日期、房源映射和自定义字段。','リクエスト拒否 (400)。日付、物件の対応、カスタム項目を確認してください。','Request rejected (400). Check dates, property mappings and custom fields.'],
        'hostex_request'=>['请检查令牌和请求格式。','トークンとリクエスト形式を確認してください。','Check the token and request format.'],
        'hostex_http_401','http_401'=>['请检查访问令牌是否有效 (401)。','アクセストークンの有効性を確認してください (401)。','Check that the access token is valid (401).'],
        'hostex_http_403','http_403'=>['无权限 (403)，请检查令牌的读写权限。','アクセス拒否 (403)。トークンの読み書き権限を確認してください。','Access denied (403). Check token read/write permissions.'],
        'hostex_http_404','http_404'=>['找不到资源 (404)，请核实房源和订单。','対象なし (404)。物件と予約を確認してください。','Not found (404). Verify the property and reservation.'],
        'hostex_http_429','http_429'=>['请求过于频繁 (429)，请稍后重试。','リクエスト過多 (429)。時間をおいて再試行してください。','Rate limited (429). Wait before retrying.'],
        'hostex_transport','hostex_http_0','http_0'=>['连接失败，请检查网络和 TLS。','接続失敗。ネットワークと TLS を確認してください。','Connection failed. Check network and TLS settings.'],
        'hostex_missing'=>['未找到订单，请确认订单编号及状态。','予約が見つかりません。予約番号と状態を確認してください。','Hostex reservation not found. Check the reservation code and status.'],
        'hostex_verify'=>['写入验证失败，请检查自定义字段和写入权限。','書き込み確認に失敗しました。カスタム項目と書き込み権限を確認してください。','Field write verification failed. Check custom fields and write access.'],
        'hostex_job'=>['订单同步失败，请检查映射、日期和人数。','予約同期失敗。物件の対応、日付、人数を確認してください。','Reservation sync failed. Check mappings, dates and guest count.'],
        'hostex_scan'=>['核对失败，请测试连接并确认订单读取权限。','照合失敗。接続をテストし、予約の読み取り権限を確認してください。','Reservation scan failed. Test connectivity and check reservation read access.'],
        'hostex_api'=>['API 请求失败，请检查令牌权限后重试。','API エラー。トークンの権限を確認して再試行してください。','API request failed. Check token permissions and retry.'],
        'hostex_busy','busy'=>['正在处理其他任务，请稍后重试。','処理中です。後で再試行してください。','Another task is running. Try again shortly.'],
        'hostex_mapping','hostex_empty','mapping'=>['请将房源映射到已启用的酒店。','物件を有効なホテルに割り当ててください。','Map properties to active hotels.'],
        'hostex_url','invalid_target','address_forbidden','dns_failed'=>['请检查公开 HTTPS 网址及 DNS。','公開 HTTPS URL と DNS を確認してください。','Check the public HTTPS URL and DNS records.'],
        'hostex_response','hostex_properties','hostex_property'=>['响应格式异常，请检查 Hostex API 版本。','応答形式が不正です。Hostex API のバージョンを確認してください。','Unexpected response. Check the Hostex API version.'],
        default=>['请测试连接并检查房源映射后重试。','接続をテストし、物件の対応を確認して再試行してください。','Test the connection and verify property mappings before retrying.'],
    };
}

function hostex_panel(): void {
    global $lang;
    $tr=static fn($zh,$ja,$en)=>e(match ($lang) {'ja'=>$ja,'en'=>$en,default=>$zh});
    $form='<form method="post" action="admin.php?view=integration#module-hostex">'.csrf_field();
    try { $c=hx_config(); }
    catch (Throwable $e) {
        echo '<p>Hostex · '.$tr('无法读取安全配置。','安全な設定を読み込めません。','Cannot read private settings.').'</p>';
        return;
    }
    $active=hx_active_hotels();
    $locked=$c['direct'] || $c['enabled'] || $c['webhook_id'];
    ?>
    <section class="card"><h3>Hostex · <?= $c['direct']?$tr('订单号直连已启用','予約番号リンク有効','Reservation code links enabled'):($c['enabled']?$tr('随机链接同步已启用','ランダムリンク同期が有効','Random link sync enabled'):$tr('已停用','無効','Disabled')) ?></h3>
    <?php if (isset($_SESSION['hx_error'])): ?>
    <p role="alert"><?= $tr(...$_SESSION['hx_error']) ?></p>
    <?php unset($_SESSION['hx_error']); endif; ?>
    <?php if ($c['enabled']): ?>
    <?= $form ?><button name="action" value="hostex_sync_now"><?= $tr('立即同步','今すぐ同期','Sync now') ?></button></form>
    <?php try {
        $health=hx_health();
        $stamp=static fn($time)=>$time?date('Y-m-d H:i:s T',(int)$time):'—'; ?>
    <p class="help"><?= $tr('成功','成功','Succeeded') ?>: <?= (int)$health['succeeded'] ?> · <?= $tr('待同步','処理待ち','Pending') ?>: <?= (int)$health['pending'] ?> · <?= $tr('失败','失敗','Failed') ?>: <?= (int)$health['failed'] ?> · <?= $tr('核对失败','照合失敗','Scan failures') ?>: <?= (int)$health['scan_failures'] ?></p>
    <p class="help"><?= $tr('上次核对','最終照合','Last scan') ?>: <?= $stamp($health['last_scan']) ?> <?= $health['scanning']?$tr('核对中','照合中','Scanning'):'' ?><br>
    <?= $tr('上次成功','前回の成功','Last success') ?>: <?= $stamp($health['last_success']) ?><br>
    <?= $tr('上次 Webhook','最終 Webhook','Last webhook') ?>: <?= $stamp($health['last_webhook']) ?></p>
    <?php if (!empty($health['last_error'])): ?>
    <p><?= $tr('最近失败原因','直近のエラー','Last error') ?>: <?= $tr(...hx_failure($health['last_error'])) ?></p>
    <?php endif; } catch(Throwable){ echo '<p>'. $tr('同步状态不可用','同期状態を取得できません','Sync status unavailable').'</p>'; } endif; ?>
    <?php if (!empty($_SESSION['hx_test_ok'])): unset($_SESSION['hx_test_ok']); ?>
    <p><?= $tr('只读连接成功。','読み取りテストに成功しました。','Read-only connection succeeded.') ?></p>
    <?php endif; ?>
    <p class="help"><?= $tr('自动同步登记链接，需要可写令牌和定时任务。凭据加密保存在网站目录外，不随备份恢复。','登録リンクの自動同期には書き込み可能なトークンと定期実行が必要です。認証情報は公開領域外に暗号化して保存され、復元対象外です。','Registration link sync requires a writable token and scheduled worker. Credentials are encrypted outside the web root and excluded from backups.') ?></p>
    <?= $form ?>
    <?php if (!$locked): ?>
    <label>Hostex Access Token <input type="password" name="token" maxlength="4096" autocomplete="new-password" placeholder="<?= $c['token']?$tr('留空保留','空欄で維持','Leave blank to keep'):'' ?>"></label>
    <label><?= $tr('本系统公开根网址','このシステムの公開ベース URL','Public base URL of this installation') ?>
    <input type="url" name="base_url" placeholder="https://hotel.example/checkin/" value="<?= e($c['base_url'] ?: hx_suggest_url()) ?>" required></label>
    <button name="action" value="hostex_save"><?= $tr('保存并获取房源','保存して物件を取得','Save and fetch properties') ?></button>
    <?php endif; ?>
    <button class="secondary" name="action" value="hostex_test" formnovalidate><?= $tr('测试连接（只读）','接続テスト（読み取りのみ）','Test connection (read only)') ?></button></form>
    <?php if (!$c['direct'] && $c['base_url']): ?><p>Webhook: <code><?= e($c['base_url']) ?>hostex_webhook.php</code></p><?php endif; ?>
    <?php if ($c['properties']): ?>
    <?= $form ?><h4><?= $tr('房源 → 酒店','物件 → ホテル','Property → Hotel') ?></h4>
    <?php foreach ($c['properties'] as $id=>$title): $selected=$c['mapping'][$id]??0; ?>
    <label><?= e($title) ?> #<?= e($id) ?>
    <select name="mapping[<?= e($id) ?>]" <?= $locked?'disabled':'' ?>>
    <option value=""><?= $selected && !isset($active[$selected])?$tr('酒店已停用','ホテル無効','Hotel disabled'):$tr('不同步','同期しない','Skip') ?></option>
    <?php foreach ($active as $key=>$name): ?><option value="<?= e($key) ?>" <?= $key===$selected?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?>
    </select></label>
    <?php endforeach; ?>
    <?php if (!$locked): ?><button name="action" value="hostex_map"><?= $tr('保存映射','対応を保存','Save mappings') ?></button><?php endif; ?></form>
    <?php endif; ?>
    <?php if ($locked || $c['mapping']): ?>
    <?= $form ?>
    <?php if ($c['direct'] || !$locked): ?>
    <p class="help"><?= $tr(
        '订单号不是密钥，知道或猜到订单号的人可能打开登记页。直连依赖 Hostex API 实时查询，退房日日本时间 11:00 失效。尚未验证 Hostex 是否会替换模板变量，请先试发并核对实际链接。',
        '予約番号は秘密鍵ではありません。番号を知っている人や推測した人も登録画面を開ける可能性があります。毎回 Hostex API への照会が必要で、チェックアウト日の日本時間 11:00 に失効します。変数の置換は未確認です。テスト送信して実際のリンクを確認してください。',
        'Reservation codes are not secret. Anyone who knows or guesses a code may open the registration page. Direct links require a live Hostex API lookup and expire at 11:00 JST on checkout day. Template substitution is unverified. Send a test message and check the resulting link first.'
    ) ?></p>
    <?php endif; ?>
    <?php if ($c['direct']): ?>
    <label><?= $tr('复制消息模板链接','メッセージ用リンクをコピー','Copy this link into your message template') ?>
    <input type="text" readonly value="<?= e($c['base_url']) ?>?o={{reservation_code}}"></label>
    <button name="action" value="hostex_disable"><?= $tr('停用订单号直连','予約番号リンクを無効にする','Disable reservation code links') ?></button>
    <?php elseif ($locked): ?>
    <button name="action" value="hostex_disable"><?= $c['enabled']?$tr('停用并删除本系统创建的 Webhook','無効化して本システムの Webhook を削除','Disable and remove this installation’s webhook'):$tr('重试删除 Webhook','Webhook 削除を再試行','Retry webhook removal') ?></button>
    <?php else: ?>
    <button name="action" value="hostex_direct"><?= $tr('启用订单号直连（只读）','予約番号リンクを有効にする（読み取り専用）','Enable reservation code links (read only)') ?></button>
    <button name="action" value="hostex_enable"><?= $tr('启用已保存的映射并创建 Webhook','保存済みの対応で有効化し Webhook を作成','Enable saved mappings and create webhook') ?></button>
    <?php endif; ?></form>
    <?php endif; ?></section>
    <?php
}
