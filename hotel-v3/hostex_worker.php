<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR,"Hostex worker unavailable.\n");
    exit(1);
});
define('REG_API',true);
require_once __DIR__.'/app.php';
require_once __DIR__.'/integration.php';
require_once __DIR__.'/hostex.php';
require_once __DIR__.'/hostex_sync.php';
require_once __DIR__.'/relay.php';
$enabled = !empty(hx_config()['enabled']);
if ($enabled) {
    hx_exec('UPDATE worker_health SET last_worker=:now WHERE id=1',['now'=>time()]);
    // Release the synchronization and settings locks between slices. Keep the
    // original first pass and relay delivery ahead of the optional catch-up.
    $stopAt = time()+180;
    $more = hx_run(20,true);
    try { relay_drain(20); } catch (Throwable) { error_log('Reservation relay unavailable.'); }
}
try { relay_feed_refresh(true); } catch (Throwable) { error_log('Relay feed refresh unavailable.'); }
if ($enabled && $more) {
    for ($slice=1; $slice<10 && time()<$stopAt; ++$slice) {
        usleep(250000);
        if (!hx_run(20,true)) break;
    }
}
$status = ['enabled'=>$enabled]+hx_health();
echo json_encode($status,JSON_THROW_ON_ERROR).PHP_EOL;
exit($status['failed'] || $status['scan_failures'] ? 1 : 0);