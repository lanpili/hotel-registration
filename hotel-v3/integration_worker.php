<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require __DIR__.'/app.php';
require __DIR__.'/integration.php';

function deliver_event(array $item,string $url,string $secret):string {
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
        CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_RESOLVE=>[$host.':'.$port.':'.$ip],
        CURLOPT_WRITEFUNCTION=>static fn($ch,$chunk)=>strlen($chunk)
    ]))return 'config_error';
    if(!curl_exec($ch)||curl_getinfo($ch,CURLINFO_PRIMARY_IP)!==$ip)return 'transport_error';
    $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    return $status>=200&&$status<300?'':'http_'.$status;
}
for($n=0;$n<20;$n++){
    $db->exec('BEGIN IMMEDIATE');
    $url=setting('integration_webhook_url');
    $secret=integration_secret();
    if(!integration_enabled('webhook')||!$secret||!$url){$db->exec('COMMIT');break;}
    $now=date('c');
    $item=rows('SELECT * FROM integration_outbox WHERE attempts<6 AND delivered_at IS NULL
        AND available_at<=:now AND (locked_at IS NULL OR locked_at<:stale) ORDER BY available_at,id LIMIT 1',
        ['now'=>$now,'stale'=>date('c',time()-90)])[0]??null;
    if(!$item){$db->exec('COMMIT');break;}
    $id=$item['id'];$lease=bin2hex(random_bytes(16));
    query('UPDATE integration_outbox SET locked_at=:now,lease=:lease WHERE id=:id',compact('now','lease','id'));
    $db->exec('COMMIT');
    try{$error=deliver_event($item,$url,$secret);}catch(Throwable){$error='target_error';}
    $attempt=$item['attempts']+1;
    $next=date('c',time()+([60,300,900,1800,3600,0][$attempt-1]));
    query('UPDATE integration_outbox SET attempts=:attempt,locked_at=NULL,lease=NULL,available_at=:next,
        delivered_at=:ok,failed_at=COALESCE(:bad,failed_at),last_error=:error WHERE id=:id AND lease=:lease',
        compact('id','lease','attempt','next','error')+['ok'=>$error?null:date('c'),'bad'=>$error?date('c'):null]);
}
