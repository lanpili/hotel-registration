<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require __DIR__.'/app.php';
require __DIR__.'/backup.php';
require __DIR__.'/auto_backup.php';
$created=run_auto_backup();
echo $created?"Automatic backup created.\n":"No backup due.\n";
if(setting('auto_backup_error')!=='')exit(1);
