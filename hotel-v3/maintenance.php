<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require __DIR__.'/app.php';
require __DIR__.'/backup.php';
require __DIR__.'/auto_backup.php';
backup_gc();
$capacity=backup_capacity();
if($capacity['warn'])fwrite(STDERR,sprintf("Backup capacity warning: DB %.2f/64 MiB, total %.2f/512 MiB, files %d/%d, free %s MiB.\n",
    $capacity['db']/BACKUP_MIB,$capacity['total']/BACKUP_MIB,$capacity['files'],BACKUP_MAX_FILES,
    $capacity['free']===false?'unknown':(string)floor($capacity['free']/BACKUP_MIB)));
$created=run_auto_backup();
if(setting('auto_backup_error')!==''){
    fwrite(STDERR,"Automatic backup failed. Check capacity, file integrity and permissions.\n");
    exit(1);
}
echo $created?"Automatic backup created.\n":"No backup due.\n";
