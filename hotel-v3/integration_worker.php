<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require __DIR__.'/app.php';
require __DIR__.'/integration.php';
require __DIR__.'/delivery.php';

function worker_status(string $code):void {
    query("INSERT OR REPLACE INTO integration_settings(key,value) VALUES('cron_status',:v)",['v'=>date('c').' · '.$code]);
}
try{
    $option=$argv[1]??'';
    if($option==='--check'){
        $reason=delivery_config_error(setting('integration_webhook_url'),integration_secret());
        echo 'PHP '.PHP_VERSION.' · '.($reason?:'config_ok').' · pending='.
            $db->querySingle('SELECT count(*) FROM integration_outbox WHERE delivered_at IS NULL').PHP_EOL;
        exit($reason?1:0);
    }
    if($option==='--event'&&preg_match('/^[a-f0-9-]{36}$/D',$argv[2]??'')){
        [, $result]=delivery_once('event',$argv[2]);
        exit($result?1:0);
    }
    if($option!=='')exit(2);
    worker_status('running');
    try{desk_trim_delivered();}catch(Throwable){error_log('Hotel: delivery log cleanup failed');}
    $sent=0;$failed=0;$last='';
    for($n=0;$n<20;$n++){
        [, $code]=delivery_once();
        if($code==='idle')break;
        if($code===''){$sent++;continue;}
        $last=$code;
        if(in_array($code,['url_missing','secret_unavailable','curl_missing','webhook_disabled'],true))break;
        $failed++;
    }
    worker_status(trim("sent=$sent failed=$failed $last"));
    if($last!==''&&$last!=='webhook_disabled'){fwrite(STDERR,$last.PHP_EOL);exit(1);}
}catch(Throwable){
    fwrite(STDERR,"worker_error\n");
    exit(1);
}
