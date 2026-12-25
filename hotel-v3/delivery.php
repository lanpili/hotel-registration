<?php
// All entry points take the same short SQLite lease. Network I/O is outside it.
function delivery_config_error(string $url,string $secret):string {
    if(!integration_enabled('webhook'))return 'webhook_disabled';
    if($url==='')return 'url_missing';
    if($secret==='')return 'secret_unavailable';
    if(!function_exists('curl_init'))return 'curl_missing';
    return '';
}

function deliver_event(array $item,string $url,string $secret,bool $inline=false):array {
    [$host,$ip,$port]=integration_target($url);
    $body=$item['payload'];
    $timestamp=time();
    $signature=hash_hmac('sha256',$timestamp.'.'.$body,$secret);
    $ch=curl_init($url);
    if(!curl_setopt_array($ch,[
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Arashi-Event: '.$item['event_type'],
            'X-Arashi-Event-ID: '.$item['event_id'],'X-Arashi-Timestamp: '.$timestamp,
            'X-Arashi-Signature: sha256='.$signature],
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
        CURLOPT_CONNECTTIMEOUT=>($inline?1:2),CURLOPT_TIMEOUT=>($inline?2:5),CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_RESOLVE=>[$host.':'.$port.':'.$ip],
        CURLOPT_WRITEFUNCTION=>static fn($ch,$chunk)=>strlen($chunk)
    ]))return [0,'config_error'];
    $ok=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if(!$ok)return [$status,match(curl_errno($ch)){
        6=>'dns_failed',7=>'connect_failed',28=>'timeout',35=>'tls_failed',
        51,60,77=>'certificate_error',default=>'transport_error'
    }];
    if(curl_getinfo($ch,CURLINFO_PRIMARY_IP)!==$ip)return [$status,'address_mismatch'];
    return [$status,$status>=200&&$status<300?'':'http_'.$status];
}

// test creates and claims a single event atomically. retry never claims a different row.
function delivery_once(string $mode='cron',int|string $target=0):array {
    global $db;
    $db->exec('BEGIN IMMEDIATE');
    try{
        $url=setting('integration_webhook_url');
        $secret=integration_secret();
        $problem=delivery_config_error($url,$secret);
        if($problem!==''){
            // The web request owns only its new event; never touch another worker's lease.
            if(in_array($mode,['event','inline'],true)&&$problem!=='webhook_disabled'){
                query('UPDATE integration_outbox SET last_error=:error,failed_at=:now
                    WHERE event_id=:event AND delivered_at IS NULL AND locked_at IS NULL AND attempts=0',
                    ['error'=>$problem,'now'=>date('c'),'event'=>$target]);
            }
            $db->exec('COMMIT');
            return [0,$problem];
        }
        if($mode==='test')$target=integration_queue('webhook.test',0,[]);
        $now=date('c');
        $args=['stale'=>date('c',time()-90)];
        $filter='delivered_at IS NULL AND (locked_at IS NULL OR locked_at<:stale)';
        if($mode==='retry'){
            $filter.=' AND id=:id';
            $args['id']=$target;
        }else{
            $filter.=' AND attempts<6 AND available_at<=:now';
            $args['now']=$now;
            if($mode!=='cron'){
                $filter.=' AND event_id=:event';
                $args['event']=$target;
            }
        }
        $item=rows('SELECT * FROM integration_outbox WHERE '.$filter.' ORDER BY available_at,id LIMIT 1',$args)[0]??null;
        if(!$item){
            $db->exec('COMMIT');
            return [0,$mode==='cron'?'idle':'not_pending_or_busy'];
        }
        $id=$item['id'];
        $lease=bin2hex(random_bytes(16));
        query('UPDATE integration_outbox SET locked_at=:now,lease=:lease WHERE id=:id',compact('now','lease','id'));
        $db->exec('COMMIT');
    }catch(Throwable $e){
        $db->exec('ROLLBACK');
        throw $e;
    }
    try{[$status,$error]=deliver_event($item,$url,$secret,$mode==='inline');}
    catch(Throwable $e){
        $status=0;
        $error=in_array($e->getMessage(),['dns_failed','address_forbidden','invalid_target'],true)?$e->getMessage():'transport_error';
    }
    $attempt=$item['attempts']>=6?1:$item['attempts']+1;
    $next=date('c',time()+[60,300,900,1800,3600,0][$attempt-1]);
    query('UPDATE integration_outbox SET attempts=:attempt,locked_at=NULL,lease=NULL,available_at=:next,
        delivered_at=:ok,failed_at=COALESCE(:bad,failed_at),last_error=:error WHERE id=:id AND lease=:lease',
        compact('id','lease','attempt','next','error')+['ok'=>$error?null:date('c'),'bad'=>$error?date('c'):null]);
    return [$status,$error];
}

// Schedule only after COMMIT. Wait for the complete response, including admin HTML.
function delivery_on_commit(?string $event):void {
    if($event===null)return;
    if(function_exists('ignore_user_abort'))ignore_user_abort(true);
    if(function_exists('register_shutdown_function')){
        register_shutdown_function('delivery_after_response',$event);
    }else{
        delivery_after_response($event,false);
    }
}

// Never drain unrelated rows on a web request.
function delivery_after_response(string $event,bool $mayFinish=true):void {
    try{
        if($mayFinish&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $finished=false;
        foreach(['fastcgi_finish_request','litespeed_finish_request'] as $finish){
            if(!$mayFinish||!function_exists($finish))continue;
            try{$finished=(bool)$finish();}catch(Throwable){$finished=false;}
            if($finished)break;
        }
        // Plain CGI: perform one bounded transfer, not an unverified shell launch.
        delivery_once($finished?'event':'inline',$event);
    }catch(Throwable){
        // A failed write/lease must not turn an already saved registration into an error.
        error_log('Hotel webhook: dispatch incomplete; check pending events');
    }
}

function delivery_message(int $status,string $error):string {
    global $lang;
    $labels=[
        ''=>['投递成功','配信成功'],
        'http_401'=>['接收端拒绝认证，请核对签名与时间','認証失敗。署名と時刻を確認してください'],
        'http_403'=>['接收端禁止访问','アクセス拒否'],
        'http_404'=>['未找到接收路径','送信先パスが見つかりません'],
        'http_405'=>['接收路径不接受 POST','POST が許可されていません'],
        'http_429'=>['接收端限流','送信先でレート制限中'],
        'config_error'=>['cURL 配置失败','cURL 設定エラー'],
        'webhook_disabled'=>['Webhook 未启用','Webhook は無効です'],
        'secret_unavailable'=>['当前 PHP 无法读取密钥，请检查目录权限','PHP が鍵を読み取れません'],
        'url_missing'=>['未配置接收地址','送信先が未設定です'],
        'not_pending_or_busy'=>['事件已处理或正在投递','処理済みまたは配信中です'],
        'curl_missing'=>['PHP 未启用 cURL','PHP cURL が無効です'],
        'dns_failed'=>['无法解析公网 IPv4','IPv4 の名前解決に失敗しました'],
        'address_forbidden'=>['接收地址不属于允许的公网范围','許可されていない送信先です'],
        'certificate_error'=>['证书校验失败','証明書の検証に失敗しました'],
        'connect_failed'=>['无法连接接收端','接続できません'],
        'timeout'=>['连接或响应超时','タイムアウト'],
        'tls_failed'=>['TLS 握手失败','TLS 接続失敗'],
    ];
    $jp=$lang==='ja';
    $fallback=match(true){
        $status>=500=>['接收端服务异常','送信先サーバーエラー'],
        $status>=400=>['接收端拒绝请求','送信先がリクエストを拒否しました'],
        $status>=300=>['不跟随重定向，请配置最终地址','リダイレクト不可。最終 URL を指定してください'],
        default=>['投递失败','配信失敗']
    };
    $text=($labels[$error]??$fallback)[(int)$jp];
    return ($status?'HTTP '.$status:($jp?'HTTP 応答なし':'未收到 HTTP 响应')).' · '.$text.($error?' ('.$error.')':'');
}
