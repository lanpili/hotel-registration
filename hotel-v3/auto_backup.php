<?php
function auto_backup_schedule(): string {
    $value=setting('auto_backup_schedule');
    return in_array($value,['daily','weekly','monthly'],true)?$value:'off';
}
function auto_backup_retention(): int { return max(1,min(60,(int)(setting('auto_backup_retention')?:14))); }
function auto_backup_list(): array { return backup_saved_list(false); }
function backup_saved_list(bool $safety,bool $manual=false): array {
    $dir=PRIVATE_DIR.'/backups';if(is_link($dir)||!is_dir($dir))return [];
    $out=[];
    $pattern=$safety?'/\Abefore-restore-\d{8}-\d{6}-(?:[a-f0-9]{6}|[a-f0-9]{12})\.zip\z/':'/\Aauto-\d{8}-\d{6}-[a-f0-9]{6}\.zip\z/';
    if($manual)$pattern='/\Amanual-\d{8}-\d{6}-[a-f0-9]{12}\.zip\z/';
    foreach(scandir($dir) as $name){
        $path=$dir.'/'.$name;
        if(preg_match($pattern,$name)&&!is_link($path)&&is_file($path))$out[]=['name'=>$name,'size'=>filesize($path)];
    }
    usort($out,static fn($a,$b)=>strcmp($b['name'],$a['name']));
    return $out;
}
function backup_history(): array {
    $all=array_merge(backup_saved_list(true),auto_backup_list(),backup_saved_list(false,true));
    $stamp=static fn($file)=>preg_replace('/^[a-z-]+/','',$file['name']);
    usort($all,static fn($a,$b)=>strcmp($stamp($b),$stamp($a)));
    return $all;
}
function put_setting(string $key,string $value): void { query('INSERT OR REPLACE INTO settings(key,value) VALUES(:key,:value)',['key'=>$key,'value'=>$value]); }
function trim_auto_backups(?string $verified=null): void {
    $all=auto_backup_list();
    $keep=auto_backup_retention();
    if(count($all)<=$keep)return;
    // Settings changes can also trigger rotation. Never rely solely on filenames.
    if($verified!==$all[0]['name']){
        try{backup_inspect(PRIVATE_DIR.'/backups/'.$all[0]['name']);}
        catch(Throwable $error){return;}
    }
    foreach(array_slice($all,$keep) as $old)unlink(PRIVATE_DIR.'/backups/'.$old['name']);
}
function auto_backup_period(string $schedule,DateTimeImmutable $when): string {
    return $schedule.':'.$when->format(match($schedule){'weekly'=>'o-W','monthly'=>'Y-m',default=>'Y-m-d'});
}
function auto_backup_warning(): string {
    $schedule=auto_backup_schedule();
    if($schedule==='off')return '';
    if(setting('auto_backup_error')!=='')return 'failed';
    $now=new DateTimeImmutable('now');
    $time=setting('auto_backup_last_time');
    $last=DateTimeImmutable::createFromFormat(DATE_ATOM,$time);
    if(!$last||$last->format(DATE_ATOM)!==$time||$last>$now)return 'overdue';
    $last=$last->setTimezone($now->getTimezone());
    return auto_backup_period($schedule,$last)===auto_backup_period($schedule,$now)?'':'overdue';
}
function run_auto_backup(): bool {
    $schedule=auto_backup_schedule();if($schedule==='off')return false;
    $now=new DateTimeImmutable('now');
    $period=auto_backup_period($schedule,$now);
    if(setting('auto_backup_last_period')===$period)return false;
    $lock=fopen(PRIVATE_DIR.'/auto-backup.lock','c');
    if(!$lock)return false;
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return false;}
    try{
        if(setting('auto_backup_last_period')===$period)return false;
        $dir=backup_directory();
        $zip=make_backup();$name='auto-'.$now->format('Ymd-His-u').'.zip';
        if(!rename($zip,$dir.'/'.$name)){unlink($zip);throw new RuntimeException(t('保存失败，请稍后重试。'));}
        put_setting('auto_backup_last_period',$period);
        put_setting('auto_backup_last_time',$now->format('c'));
        put_setting('auto_backup_error','');
        trim_auto_backups($name);
        return true;
    }catch(Throwable $error){put_setting('auto_backup_error',date('c'));error_log('Automatic backup failed: '.get_class($error));return false;}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}