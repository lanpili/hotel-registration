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
    unset($_SESSION['hx_error'],$_SESSION['hx_result']);
    try {
        hx_admin_action($action);
        if (in_array($action,['hostex_progress','hostex_sync_now','hostex_retry'],true)) $_SESSION['hx_result']=$action;
    }
    catch (Throwable $e) {
        // Retain only fixed local messages, never the remote response or exception text.
        $_SESSION['hx_error']=hx_failure($e->getMessage());
        throw $e;
    }
}

function hx_admin_action(string $action): void {
    if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) throw new RuntimeException('hostex_https');
    if ($action==='hostex_retry') {
        if (!hx_code($_POST['stay']??null)) throw new RuntimeException('hostex_unknown_stay');
        hx_run(1,false,true,false,$_POST['stay']);
        return;
    }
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
        // Saving a different token can also reset property mappings.
        if (in_array($action,['hostex_disable','hostex_map','hostex_save'],true)
            && function_exists('relay_accepts') && relay_accepts()) throw new RuntimeException('hostex_relay');
        if ($c['direct']) {
            if ($action!=='hostex_disable') throw new RuntimeException('hostex_disable_first');
            $c['direct']=false;
            hx_store($c);
            return;
        }
        if ($action==='hostex_progress') {
            if (!$c['enabled']) throw new RuntimeException('hostex_disabled');
            $c['progress']=($_POST['progress']??'')==='1';
            $c['tags']=$c['progress'] && ($_POST['tags']??'')==='1';
            hx_store($c);
            return;
        }
        if ($action==='hostex_disable') {
            $c['progress']=$c['tags']=false;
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
        'hostex_relay'=>['请先停用消息中继。','先にメッセージ中継を無効にしてください。','Disable message relay first.'],
        'hostex_request'=>['请检查令牌和请求格式。','トークンとリクエスト形式を確認してください。','Check the token and request format.'],
        'hostex_http_401','http_401'=>['请检查访问令牌是否有效 (401)。','アクセストークンの有効性を確認してください (401)。','Check that the access token is valid (401).'],
        'hostex_http_403','http_403'=>['无权限 (403)，请检查令牌的读写权限。','アクセス拒否 (403)。トークンの読み書き権限を確認してください。','Access denied (403). Check token read/write permissions.'],
        'hostex_http_404','http_404'=>['找不到资源 (404)，请核实房源和订单。','対象なし (404)。物件と予約を確認してください。','Not found (404). Verify the property and reservation.'],
        'hostex_http_429','http_429'=>['请求过于频繁 (429)，请稍后重试。','リクエスト過多 (429)。時間をおいて再試行してください。','Rate limited (429). Wait before retrying.'],
        'hostex_transport','hostex_http_0','http_0'=>['连接失败，请检查网络和 TLS。','接続失敗。ネットワークと TLS を確認してください。','Connection failed. Check network and TLS settings.'],
        'hostex_unknown_stay'=>['请输入待处理、失败或有效绑定的住宿编号（stay_code）。首次导入请用立即同步。','処理待ち・失敗・連携中の stay_code を入力してください。初回は今すぐ同期を使用してください。','Enter a pending, failed or actively linked stay_code. Use Sync now for initial discovery.'],
        'hostex_missing'=>['未找到订单，请确认订单编号及状态。','予約が見つかりません。予約番号と状態を確認してください。','Hostex reservation not found. Check the reservation code and status.'],
        'hostex_progress_conflict'=>['链接已核对。请检查已提交名簿和订单人数后单笔重试。','リンク確認済み。提出済み名簿と予約人数を確認し、1件再試行してください。','Link checked. Compare the submitted roster with the booked count, then retry the stay.'],
        'hostex_verify'=>['写入验证失败，请检查自定义字段和标签的读写权限，再单笔重试。','書き込み確認に失敗しました。カスタム項目とタグの読み書き権限を確認し、1件再試行してください。','Hostex write verification failed. Check custom field and tag permissions, then retry the stay.'],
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

// Never use the web SAPI executable as a cron command.
function hx_cli_path(): string {
    $version=PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
    $paths=PHP_SAPI==='cli'?[PHP_BINARY]:[];
    foreach (array_unique([PHP_BINDIR,'/usr/local/bin','/usr/bin']) as $dir) {
        foreach (['php'.$version,'php'.str_replace('.','',$version),'php'] as $name) $paths[]=$dir.'/'.$name;
    }
    foreach ($paths as $path) {
        if (str_starts_with($path,'/') && @is_file($path) && @is_executable($path)
            && preg_match('/^php(?:[0-9.]+)?$/D',basename(@realpath($path) ?: $path))) return $path;
    }
    return '';
}

function hx_cron_arg(string $path): string {
    return preg_match('~\A/[a-zA-Z0-9_./-]+\z~',$path) ? $path : "'".str_replace("'", "'\\''", $path)."'";
}

function hx_status_fragment(array $health): void {
    global $lang;
    $tr=static fn($zh,$ja,$en)=>e(match ($lang) {'ja'=>$ja,'en'=>$en,default=>$zh});
    $pending=(int)$health['pending'];
    $issue=$health['failed'] || $health['scan_failures'];
    $phase=match(true){
        (bool)$issue=>$tr('有失败任务或核对异常','失敗または照合エラーあり','Check errors below'),
        $health['scanning']=>$tr('正在核对订单','予約を照合中','Scanning reservations'),
        $pending && !$health['ready']=>$tr('等待重试','再試行待ち','Waiting to retry'),
        $pending>0=>$tr('有待同步任务','同期待ちあり','Queued for sync'),
        !$health['last_scan']=>$tr('等待首次全量核对','初回の全件照合待ち','Awaiting first full scan'),
        default=>$tr('暂无待同步任务','処理待ちなし','Queue empty'),
    };
    ?>
    <div class="hx-overview" data-hx-pending="<?= $pending ?>" data-hx-success="<?= (int)$health['succeeded'] ?>" data-hx-estimate="<?= (int)($pending && !$issue && !$health['scanning'] && $health['ready']===$pending) ?>">
      <strong><?= $phase ?></strong> · <?= $tr('待同步','処理待ち','Pending') ?> <b><?= $pending ?></b>
      <p><?= $tr('今日已核验链接 / 本站关联的未到期住宿','本日リンク確認済み / 連携中の有効な滞在','Links verified today / unexpired linked stays') ?>：<?= (int)$health['verified_today'] ?> / <?= (int)$health['linked'] ?></p>
      <small class="help"><?= $tr('按住宿去重，未核验不等于缺失。尚未关联的订单不计入。','滞在単位で集計。未確認は欠落を意味しません。未連携は対象外です。','Unique stays only. Unverified does not mean missing. Unlinked bookings are excluded.') ?></small>
    </div>
    <?php
        $worker=(int)($health['last_worker']??0);
        $stamp=static fn($time)=>$time?date('Y-m-d H:i:s T',(int)$time):'—'; ?>
    <p class="help"><?= $tr('CLI 上次运行','CLI 最終実行','Last CLI worker run') ?>: <?= $worker?$stamp($worker):$tr('未知','不明','Unknown') ?><br>
    <?= $tr('运行时间不代表同步成功。','実行時刻は同期の成功を示すものではありません。','A worker run does not confirm successful sync.') ?></p>
    <?php if (!$worker || $worker<time()-900): ?>
    <p role="alert"><?= $tr('最近 15 分钟没有运行记录，请检查 cron。','直近 15 分間に実行記録がありません。cron を確認してください。','No worker run recorded in the last 15 minutes. Check cron.') ?></p>
    <?php endif; ?>
    <p class="help"><?= $tr('累计成功任务（非订单数）','成功したタスクの累計（予約数ではありません）','Successful jobs (cumulative, not unique bookings)') ?>: <?= (int)$health['succeeded'] ?> · <?= $tr('待同步','処理待ち','Pending') ?>: <?= (int)$health['pending'] ?> · <?= $tr('失败','失敗','Failed') ?>: <?= (int)$health['failed'] ?> · <?= $tr('核对失败','照合失敗','Scan failures') ?>: <?= (int)$health['scan_failures'] ?></p>
    <p class="help"><?= $tr('上次全量核对完成','前回の全件照合完了','Last full scan (completed)') ?>: <?= $stamp($health['last_scan']) ?> <?= $health['full_scanning']?$tr('核对中','照合中','Scanning'):'' ?><br>
    <?= $tr('上次近期核对完成','前回の直近予約の照合完了','Last near-term scan (completed)') ?>: <?= $stamp($health['last_near']??0) ?><br>
    <?= $tr('下次近期核对','次回の直近予約の照合','Next near-term scan') ?>: <?= $stamp($health['next_near']??0) ?><br>
    <?= $tr('下次全量核对','次回の全件照合','Next full scan') ?>: <?= $stamp($health['next_full']??0) ?><br>
    <?= $tr('下次重试','次回の再試行','Next retry') ?>: <?= $stamp($health['next_retry']??0) ?><br>
    <?= $tr('以上为计划时间，到期后由定时任务处理。','予定時刻以降に定期処理が実行します。','Scheduled times indicate when work is due, not when the worker will run.') ?><br>
    <?= $tr('上次单笔有效链接核验（非全部订单）','有効なリンクの最終確認（1件）','Latest active link verified (one stay, not full coverage)') ?>: <?= $stamp($health['last_verified']??0) ?><br>
    <?= $tr('上次任务成功','前回のタスク成功','Last successful job') ?>: <?= $stamp($health['last_success']) ?><br>
    <?= $tr('上次 Webhook','最終 Webhook','Last webhook') ?>: <?= $stamp($health['last_webhook']) ?></p>
    <?php if (!empty($health['last_error'])): ?>
    <p><?= $tr('最近失败原因','直近のエラー','Last error') ?>: <?= $tr(...hx_failure($health['last_error'])) ?></p>
    <?php endif;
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
    <section class="card hx-panel"><h3>Hostex · <?= $c['enabled']?$tr('随机链接同步已启用','ランダムリンク同期が有効','Random link sync enabled'):$tr('已停用','無効','Disabled') ?></h3>
    <?php if(isset($_SESSION['hx_result'])): ?>
    <p role="status" data-hx-result="<?= e($_SESSION['hx_result']) ?>"><?= $_SESSION['hx_result']==='hostex_progress'
        ?$tr('进度设置已保存。','進捗設定を保存しました。','Progress settings saved.')
        :$tr('已执行本轮同步，请查看下方待处理和失败数量。','今回の同期を実行しました。保留と失敗の件数をご確認ください。','Sync cycle ran. Check pending and failed counts below.') ?></p>
    <?php unset($_SESSION['hx_result']); endif; ?>
    <?php if (isset($_SESSION['hx_error'])): ?>
    <p role="alert"><?= $tr(...$_SESSION['hx_error']) ?></p>
    <?php unset($_SESSION['hx_error']); endif; ?>
    <?php if ($c['enabled']): ?>
    <?= $form ?>
    <h4><?= $tr('登记进度（可选）','登録状況（任意）','Registration progress (optional)') ?></h4>
    <label class="hx-option"><input type="checkbox" role="switch" name="progress" value="1" <?= $c['progress']?'checked':'' ?>> <?= $tr('回写进度到 Hostex 自定义字段','進捗を Hostex のカスタム項目に書き戻す','Write progress to Hostex custom fields') ?></label>
    <label class="hx-option"><input type="checkbox" role="switch" name="tags" value="1" <?= $c['tags']?'checked':'' ?>> <?= $tr('同步订单标签（需启用进度回写）','予約タグも同期する（進捗の書き戻しが必要）','Sync reservation tags (requires progress writeback)') ?></label>
    <p class="help"><?= $tr('标签同步需添加和删除权限。以下名称仅供系统使用：','タグ同期には追加・削除権限が必要です。次の名前はシステム専用です：','Tag sync requires permission to add and remove tags. Reserve these names for this system:') ?> 未登记 · 部分登记 · 人数待核对 · 登记完成<br>
    <?= $tr('代表提交人数与订单总人数不一致或分批登记超员时，标签为「人数待核对」。人数一致后恢复「登记完成」，不会修改订单。','代表者の提出人数が予約人数と異なる場合や分割登録が定員を超える場合は「人数待核对」、一致すると「登记完成」に戻ります。予約は変更しません。','A submitted party size mismatch or an overfull split roster gets 人数待核对. Matching counts restore 登记完成. No booking counts are changed.') ?><br>
    <?= $tr('关闭后不会清除 Hostex 中已有的进度字段值或标签。','無効にしても Hostex の既存の進捗値やタグは削除されません。','Turning these options off leaves existing progress values and tags in Hostex.') ?></p>
    <button data-busy="<?= $tr('保存中…','保存中…','Saving…') ?>" name="action" value="hostex_progress"><?= $tr('保存设置','設定を保存','Save settings') ?></button></form>
    <div class="hx-sync">
    <h4><?= $tr('订单同步','予約の同期','Reservation sync') ?></h4>
    <?= $form ?><button class="secondary" data-busy="<?= $tr('同步中…','同期中…','Syncing…') ?>" name="action" value="hostex_sync_now"><?= $tr('立即同步','今すぐ同期','Sync now') ?></button></form></div>
    <p class="help"><?= $tr('按已保存的设置执行一轮同步，可能写入 Hostex。','保存済みの設定で1回同期します。Hostex に書き込む場合があります。','Runs one cycle using saved settings. This may write to Hostex.') ?></p>
    <?= $form ?><label><?= $tr('仅重试一笔已关联或排队的住宿','連携済みまたは処理待ちの1滞在だけ再試行','Retry one linked or queued stay') ?> · stay_code
    <input type="text" name="stay" required maxlength="128" autocomplete="off"></label>
    <button class="secondary" name="action" value="hostex_retry"><?= $tr('单笔重试','1件再試行','Retry stay') ?></button></form>
    <p class="help"><?= $tr('每日核对未来一年内入住的订单（含跨年和长期住宿），自动补写缺失的登记链接。','今後1年以内に到着する予約を毎日照合し、年越し・長期滞在を含め登録リンクの欠落を補います。','Daily checks repair missing links for arrivals over the next year, including long stays and checkouts beyond the year.') ?></p>
    <p class="help"><?= $tr('定时任务遇到积压会连续分批处理。关掉网页也能同步，不用反复点击「立即同步」。','定期処理は滞留時に続けて処理します。ページを閉じても同期します。「今すぐ同期」の連打は不要です。','The scheduled worker continues in batches while work is due, even when this page is closed. No need to press Sync now repeatedly.') ?></p>
    <div class="help" id="hx-live"><?= $tr('状态快照','状態のスナップショット','Status snapshot') ?></div>
    <div class="help" id="hx-eta"></div>
    <div id="hx-status"><?php try { hx_status_fragment(hx_health()); }
    catch(Throwable){ echo '<p>'. $tr('同步状态不可用','同期状態を取得できません','Sync status unavailable').'</p>'; } ?></div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['hx_test_ok'])): unset($_SESSION['hx_test_ok']); ?>
    <p><?= $tr('只读连接成功。','読み取りテストに成功しました。','Read-only connection succeeded.') ?></p>
    <?php endif; ?>
    <details><summary><?= $tr('定时任务 · 每 5 分钟','定期実行 · 5分ごと','Cron · every 5 minutes') ?></summary>
    <?php $cli=hx_cli_path();
    $php=$cli ?: '/PATH/TO/php';
    $script=__DIR__.'/hostex_worker.php';
    $command=hx_cron_arg($php).' '.hx_cron_arg($script);
    if ($command!==$php.' '.$script): ?>
    <p role="alert"><?= $tr('路径含特殊字符。保留引号和转义，请主机商人工核对后再使用。','パスに特殊文字があります。引用符とエスケープを残し、利用前にホストに確認してください。','Special characters in paths: keep quoting and escaping. Ask your host to review manually before use.') ?></p>
    <?php endif; ?>
    <p class="help"><?= $cli?$tr('已找到 PHP 候选路径，请确认是 CLI 版本。','検出した PHP が CLI 版か確認してください。','Confirm the detected PHP path runs the CLI version.'):$tr('未检测到 PHP CLI。请向主机商确认绝对路径并替换 /PATH/TO/php。','PHP CLI が見つかりません。サーバー会社に絶対パスを確認し、/PATH/TO/php を置き換えてください。','PHP CLI not detected. Replace /PATH/TO/php with the absolute path from your host.') ?></p>
    <label><?= $tr('执行命令','実行コマンド','Command') ?><textarea rows="3" readonly class="hx-command"><?= e($command) ?></textarea></label>
    <button type="button" class="secondary hx-copy" data-copy="command"><?= $tr('复制命令','コマンドをコピー','Copy command') ?></button>
    <span role="status"></span>
    <p><?= $tr('时间表单独设置，不要粘贴到命令栏。启用后检查 CLI 运行时间是否更新。','実行日時はコマンドと別に設定します。有効化後、CLI 最終実行の更新を確認してください。','Set the schedule separately from the command. After enabling sync, check that the CLI timestamp advances.') ?> <code>*/5 * * * *</code></p>
    <p><?= $tr('樱花主机','さくらのレンタルサーバ','Sakura') ?> · <span lang="ja">サーバーコントロールパネル → スクリプト → CRON設定 → スケジュールの追加</span><br>
    <?= $tr('「実行コマンド」只粘贴上面的命令，「分」填','「実行コマンド」に上のコマンドだけを貼り付け、「分」に','Paste only the command into 実行コマンド. Set minutes (分) to') ?> <code>*/5</code><?= $tr('，时、日、月、星期均填','、時・日・月・曜日に',', and hour, day, month and weekday to') ?> <code>*</code><?= $tr('，点击「追加する」。',' を指定して「追加する」を押します。',', then click 追加する.') ?></p>
    </details>
    <details><summary><?= $tr('设置指南与消息模板','設定ガイドとメッセージテンプレート','Setup and message templates') ?></summary>
    <ol>
    <li><?= $tr('输入令牌和公开 HTTPS 根网址，测试连接后保存并获取房源。','トークンと公開 HTTPS ベース URL を入力し、接続テスト後に保存して物件を取得します。','Enter the token and public HTTPS base URL. Test the connection, then save to fetch properties.') ?></li>
    <li><?= $tr('将房源映射到已启用的酒店，保存映射后启用同步，系统会创建 Webhook。','物件を有効なホテルに割り当てて保存し、同期を有効にすると Webhook が作成されます。','Map properties to active hotels, save mappings and enable sync to create the webhook.') ?></li>
    <li><?= $tr('先配置定时任务。同步会覆盖已有订单的 registration_link，请先核对映射并备份旧值。仅为已映射、日期和人数有效且未过期的已确认订单（accepted）发送专属链接。线下入住仍用酒店固定链接。','定期実行を設定します。既存予約の registration_link も上書きされるため、対応を確認し旧値を保存してください。専用リンクの送信対象は、対応済みで日付・人数が正しく期限内の確定予約（accepted）のみです。直接受付にはホテル固定リンクを使います。','Set up cron. Sync can overwrite registration_link on existing bookings. Check mappings and back up old values first. Send dedicated links only for mapped, unexpired accepted stays with valid dates and guest counts. Use the fixed hotel link for walk-ins.') ?></li>
    <li><?= $tr('点击「立即同步」，查看成功、待处理和失败情况。在 Hostex 测试订单中确认 registration_link 已是完整 HTTPS 网址（含 ?r=），打开核对酒店和日期。无需开启进度回写。','「今すぐ同期」で成功・保留・失敗を確認します。Hostex のテスト予約で registration_link が ?r= を含む完全な HTTPS URL になったら開いてホテルと日付を確認します。進捗の書き戻しは不要です。','Click Sync now and review successful, pending and failed jobs. On a Hostex test stay, verify registration_link contains a full HTTPS URL with ?r=. Open it and check the hotel and dates. Progress writeback is optional.') ?></li>
    <li><?= $tr('在 Hostex 自动消息的入住提醒中，用下方变量单独一行替换整个固定网址，不加域名或参数。Hostex 发送时自动替换。仅对已映射房源启用。','Hostex の自動チェックイン案内で固定 URL 全体を下の変数だけの行に置き換えます。ドメインや引数は不要です。送信時に Hostex が置換します。対象は対応済みの物件に限定します。','In the Hostex automated check-in message, replace the entire fixed URL with the variable alone on its own line. Add no domain or parameters. Hostex substitutes it at send time. Limit the rule to mapped properties.') ?></li>
    <li><?= $tr('例如入住前一天 15:00 发送。临时订单若错过发送时间，等字段写入后再补发，先查发送记录避免重复。不要在预订瞬间发送。','例：チェックイン前日の15:00に送信。直前予約で時刻を過ぎた場合は、項目の反映を待ち、送信履歴を確認して未送信なら送ります。予約直後の即時送信は避けます。','Example: send at 15:00 the day before arrival. For late bookings that miss the schedule, wait for the field, check delivery history and send only if missed. Avoid sending immediately at booking.') ?></li>
    <li><?= $tr('用自有测试账号实际接收测试消息，确认收到的是可打开的网址。若为空，查订单状态、映射、写入权限、CLI 和失败任务后重试同步；若原样显示变量，核对变量拼写和该消息渠道的变量支持。验证前暂停发送。','自分のテストアカウントで実際に受信し、URL が開くことを確認します。空欄なら予約状態・対応・書き込み権限・CLI・失敗タスクを確認して再同期。変数がそのままなら綴りと送信チャネルの変数対応を確認します。確認まで送信を止めます。','Check the delivered message in your own test inbox and open the substituted URL. If blank, check booking status, mapping, write access, CLI and failed jobs, then sync again. For a literal variable, check spelling and channel support. Pause guest sends until verified.') ?></li>
    </ol>
    <label><?= $tr('登记链接变量','登録リンク変数','Registration link variable') ?><input class="hx-variable" type="text" readonly value="{{cf.registration_link}}"></label>
    <button type="button" class="secondary hx-copy-variable" data-copy="variable"><?= $tr('复制变量','変数をコピー','Copy variable') ?></button> <span role="status"></span>
    <label><?= $tr('入住消息示例','チェックイン案内例','Check-in message example') ?><textarea class="hx-message" readonly rows="5"><?= $tr('您好！请所有入住人通过以下专属链接登记，可分次填写。请仅与本次同行人分享。','ご宿泊の皆様は次の専用リンクからご登録ください。別々に登録できます。リンクは今回の同行者だけに共有してください。','Please register everyone staying with us using the link below. You can register separately. Share this private link only with your party.') ?>&#10;{{cf.registration_link}}</textarea></label>
    <button type="button" class="secondary hx-copy-message" data-copy="message"><?= $tr('复制消息模板','案内文をコピー','Copy message template') ?></button> <span role="status"></span>
    <p><?= $tr('每次住宿一个私密链接。代表模式下仅交给代表，持链接可续填草稿；正式提交后锁定，进度 n/n 表示已提交人数，不代表与订单一致。旧分批模式保留。预填日期可改，不改变订单。改期后重新同步并核对日期；取消同步后链接失效。有效期至订单退房日日本时间 11:00。','1滞在につき1リンクです。下書きを再開できるため、代表者方式では代表者だけに渡してください。提出後はロックされ、n/n は提出人数であり予約人数との一致を示しません。従来の分割方式は維持されます。入力済みの日付を編集しても予約は変わりません。日程変更後は再同期して日付を確認してください。キャンセル同期後は無効となり、通常は予約上の退去日 11:00（日本時間）に失効します。','Share each private stay link only with the representative in party mode. The link restores drafts and locks on submission. Filed progress n/n does not imply a booking count match. Legacy split stays remain separate. Editing prefilled dates does not change the booking. After rescheduling, sync and recheck dates. Cancellation invalidates the link on sync. It expires at 11:00 JST on the booked checkout day.') ?></p>
    <p><?= $tr('下列三个变量需开启进度回写。','以下の3変数には進捗の書き戻しが必要です。','The following three variables require progress writeback.') ?></p>
    <label><?= $tr('未登记 / 部分登记 / 登记完成','未登録 / 一部登録 / 登録完了','Not started / Some registered / All registered') ?> · pending / partial / complete<input type="text" readonly value="{{cf.registration_status}}"></label>
    <label><?= $tr('已登记人数 / 总人数','登録人数 / 総人数','Registered / total guests') ?> · n/N<input type="text" readonly value="{{cf.registration_progress}}"></label>
    <label><?= $tr('剩余未登记人数','未登録の人数','Guests remaining') ?><input type="text" readonly value="{{cf.registration_remaining}}"></label>
    <p class="help"><?= $tr('本系统不会自动发送提醒。登记完成不代表身份已核实。','このシステムはリマインダーを自動送信しません。登録完了は本人確認の証明ではありません。','This system sends no automatic reminders. Completion is not proof of identity.') ?></p>
    </details>
    <details><summary><?= $tr('连接设置','接続設定','Connection settings') ?></summary>
    <p class="help"><?= $tr('令牌需要读取房源和订单、写入自定义字段及管理 Webhook 的权限。修改连接或映射前请先停用同步。','物件・予約の読み取り、カスタム項目の書き込み、Webhook 管理の権限が必要です。接続や対応を変更する前に同期を無効にしてください。','Allow property and reservation reads, custom field writes and webhook management. Disable sync before editing connections or mappings.') ?></p>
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
    </details>
    <?php if ($c['properties']): ?>
    <details><summary><?= $tr('房源 → 酒店','物件 → ホテル','Property → Hotel') ?></summary>
    <?= $form ?>
    <?php foreach ($c['properties'] as $id=>$title): $selected=$c['mapping'][$id]??0; ?>
    <label><?= e($title) ?> #<?= e($id) ?>
    <select name="mapping[<?= e($id) ?>]" <?= $locked?'disabled':'' ?>>
    <option value=""><?= $selected && !isset($active[$selected])?$tr('酒店已停用','ホテル無効','Hotel disabled'):$tr('不同步','同期しない','Skip') ?></option>
    <?php foreach ($active as $key=>$name): ?><option value="<?= e($key) ?>" <?= $key===$selected?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?>
    </select></label>
    <?php endforeach; ?>
    <?php if (!$locked): ?><button name="action" value="hostex_map"><?= $tr('保存映射','対応を保存','Save mappings') ?></button><?php endif; ?></form></details>
    <?php endif; ?>
    <?php if ($locked): ?>
    <details class="hx-advanced"><summary><?= $tr('高级设置 · 停用同步','詳細設定 · 同期を停止','Advanced · Disable sync') ?></summary>
    <p><?= $tr('请先停用消息中继。停用订单同步将停止链接更新、进度回写和消息中继，并删除本系统创建的 Webhook。','先にメッセージ中継を無効にしてください。同期を停止するとリンク更新・進捗の書き戻し・メッセージ中継が止まり、本システムの Webhook が削除されます。','Disable message relay first. Disabling sync stops link updates, progress writeback and message relay, and removes this installation’s webhook.') ?></p>
    <?php endif; ?>
    <?php if ($locked || $c['mapping']): ?>
    <?= $form ?>
    <?php if ($c['direct']): ?>
    <p><?= $tr('旧模式已停用。请先清除本地标记，再检查设置并手动启用随机链接。','旧モードは無効です。ローカルのフラグを解除し、設定を確認してからランダムリンクを有効にしてください。','The old mode is disabled. Clear the local flag and review settings before enabling random links.') ?></p>
    <button name="action" value="hostex_disable"><?= $tr('清除本地标记','ローカルフラグを解除','Clear local flag') ?></button>
    <?php elseif ($locked): ?>
    <button name="action" value="hostex_disable"><?= $c['enabled']?$tr('停用 Hostex 订单同步','Hostex 予約同期を停止','Disable Hostex reservation sync'):$tr('重试删除 Webhook','Webhook 削除を再試行','Retry webhook removal') ?></button>
    <?php else: ?>
    <button name="action" value="hostex_enable"><?= $tr('启用已保存的映射并创建 Webhook','保存済みの対応で有効化し Webhook を作成','Enable saved mappings and create webhook') ?></button>
    <?php endif; ?></form>
    <?php if ($locked): ?></details><?php endif; ?>
    <?php endif; ?>
    <script>
    (()=>{
        const panel=document.currentScript.closest('.hx-panel');
        const statusBox=panel.querySelector('#hx-status');
        if(statusBox && location.protocol==='https:'){
            const live=panel.querySelector('#hx-live'), eta=panel.querySelector('#hx-eta');
            const regular=<?= json_encode($tr('状态每 5 秒刷新','5秒ごとに状態を更新','Status refreshes every 5 seconds')) ?>;
            const stalled=<?= json_encode($tr('刷新失败，显示上次状态。请检查网络或重新登录。','更新できません。前回の状態です。接続またはログインをご確認ください。','Refresh failed. Showing previous data. Check your connection or sign in again.')) ?>;
            const estimate=<?= json_encode($tr('按当前速度，剩余处理时间预计约 % 分钟（不含等待调度）','現在の速度で残り約 % 分（定期実行の待ち時間を除く）','Estimated processing time: ~% min at current speed, excluding scheduler waits')) ?>;
            let timer, busy=false, previous=statusBox.querySelector('[data-hx-pending]')?.dataset;
            let sampled=performance.now();
            live.textContent=regular;
            function schedule(delay){
                clearTimeout(timer);
                if(!document.hidden && !busy) timer=setTimeout(refresh,delay);
            }
            async function refresh(){
                if(busy || document.hidden) return;
                busy=true;
                const controller=new AbortController();
                const timeout=setTimeout(()=>controller.abort(),10000);
                let delay=5000;
                try {
                    const r=await fetch('admin.php?hx_status=1',{cache:'no-store',mode:'same-origin',redirect:'error',signal:controller.signal});
                    if(!r.ok) throw Error();
                    const fragment=new DOMParser().parseFromString(await r.text(),'text/html').body;
                    const next=fragment.firstElementChild?.dataset;
                    if(!next?.hxPending || document.hidden) throw Error();
                    const now=performance.now(), seconds=(now-sampled)/1000;
                    const drop=Number(previous?.hxPending)-Number(next.hxPending);
                    eta.textContent='';
                    // Never extrapolate a scan, an idle interval, failed work or a growing queue.
                    if(previous?.hxEstimate==='1' && next.hxEstimate==='1' && seconds>=4 && seconds<15 && drop>0 &&
                       Number(next.hxSuccess)-Number(previous.hxSuccess)===drop){
                        eta.textContent=estimate.replace('%',Math.ceil(Number(next.hxPending)*seconds/drop/60));
                    }
                    previous=next; sampled=now;
                    statusBox.replaceChildren(...fragment.children);
                    live.textContent=regular;
                } catch {
                    previous=null; eta.textContent=''; live.textContent=stalled; delay=30000;
                } finally {
                    clearTimeout(timeout); busy=false; schedule(delay);
                }
            }
            document.addEventListener('visibilitychange',()=>{previous=null;eta.textContent='';schedule(0);});
            schedule(5000);
        }
        const progress=panel.querySelector('[name=progress]'), tags=panel.querySelector('[name=tags]');
        if(progress){
            const update=()=>{tags.disabled=!progress.checked; if(tags.disabled) tags.checked=false;};
            progress.addEventListener('change',update);
            update();
        }
        // Preserve the submitter's action in POST; disabled buttons are omitted.
        panel.addEventListener('submit',event=>{
            if(panel.hasAttribute('aria-busy')) return event.preventDefault();
            const button=event.submitter;
            if(button?.value==='hostex_disable'){
                const warning=button.closest('details').querySelector('p').textContent;
                if(!confirm(warning) || !confirm(<?= json_encode($tr('再次确认：','最終確認：','Confirm again: ')) ?>+button.textContent+'?')) return event.preventDefault();
            }
            if(!button?.dataset.busy) return;
            panel.setAttribute('aria-busy','true');
            button.dataset.label=button.textContent;
            button.textContent=button.dataset.busy;
        });
        window.addEventListener('pageshow',()=>{
            panel.removeAttribute('aria-busy');
            panel.querySelectorAll('[data-label]').forEach(b=>b.textContent=b.dataset.label);
        });
        panel.querySelectorAll('[data-copy]').forEach(button=>button.addEventListener('click',async event=>{
            const text=panel.querySelector('.hx-'+button.dataset.copy), status=event.currentTarget.nextElementSibling;
            try {
                await navigator.clipboard.writeText(text.value);
                status.textContent=<?= json_encode($tr('已复制','コピーしました','Copied')) ?>;
            } catch {
                text.focus(); text.select();
                status.textContent=<?= json_encode($tr('请手动复制','手動でコピーしてください','Copy the selected text manually')) ?>;
            }
        }));
    })();
    </script>
    </section>
    <?php
}