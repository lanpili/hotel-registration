<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Content-Type: application/json');
function hx_ack(int $status): never {
    http_response_code($status);
    echo $status===200 ? '{"ok":true}' : '{"ok":false}';
    exit;
}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') hx_ack(405);
set_exception_handler(static fn(Throwable $e)=>hx_ack(503));
define('REG_API',true);
require_once __DIR__.'/app.php';
require_once __DIR__.'/integration.php';
require_once __DIR__.'/hostex.php';
require_once __DIR__.'/hostex_sync.php';

$config = hx_config();
if (empty($config['enabled'])) hx_ack(404);
if (!in_array($_SERVER['HTTPS']??'',['on','1'],true) || empty($config['secret']) ||
    !hash_equals($config['secret'],$_SERVER['HTTP_HOSTEX_WEBHOOK_SECRET_TOKEN']??'')) hx_ack(403);
$raw = file_get_contents('php://input',false,null,0,16385);
if (strlen($raw)>16384) hx_ack(413);
$event = json_decode($raw,true,8);
if (!is_string($event['event']??null)) hx_ack(400);
if ($event['event']==='message_created') {
    require_once __DIR__.'/relay.php';
    try { relay_message($event); } catch (InvalidArgumentException) { hx_ack(400); }
    hx_ack(200);
}
if (!in_array($event['event'],['reservation_created','reservation_updated','reservation_cancelled'],true)) hx_ack(200);
try {
    $queued = hx_receive($event,$config);
} catch (InvalidArgumentException) {
    hx_ack(400);
}
if ($queued) {
    ignore_user_abort(true);
    if ($event['event']==='reservation_updated' && isset(hx_reservation_body($event)['stay_code'])) {
        try { relay_drain(2); } catch (Throwable) { error_log('Reservation relay unavailable.'); }
    }
    register_shutdown_function(static function () {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        else { while (ob_get_level() && @ob_end_flush()) {} flush(); }
        try { hx_run(2); } catch (Throwable) { /* durable job remains due */ }
    });
}
hx_ack(200);