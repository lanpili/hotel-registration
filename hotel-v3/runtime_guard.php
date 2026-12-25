<?php
// Shared lock prevents requests and scheduled jobs from running during code replacement.
$runtimePrivate=__DIR__.'/private';
if(!is_dir($runtimePrivate))mkdir($runtimePrivate,0700,true);
$hotelRuntimeLock=fopen($runtimePrivate.'/update.lock','c');
if(!$hotelRuntimeLock || !flock($hotelRuntimeLock,LOCK_SH|LOCK_NB) || is_file($runtimePrivate.'/update-maintenance.json')){
    if(PHP_SAPI!=='cli'){http_response_code(503);header('Retry-After: 60');header('Content-Type: text/plain; charset=utf-8');}
    exit("系统正在更新，请稍后重试。 / Updating, please try again shortly.\n");
}
