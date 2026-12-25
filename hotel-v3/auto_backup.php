<?php
function auto_backup_schedule(): string {
    $value=setting('auto_backup_schedule');
    return in_array($value,['daily','weekly','monthly'],true)?$value:'off';
}
function auto_backup_retention(): int { return max(1,min(60,(int)(setting('auto_backup_retention')?:14))); }
function auto_backup_list(): array {
    $dir=PRIVATE_DIR.'/backups';if(!is_dir($dir))return [];
    $out=[];
    foreach(scandir($dir) as $name)if(preg_match('/\Aauto-\d{8}-\d{6}-[a-f0-9]{6}\.zip\z/',$name)&&is_file($dir.'/'.$name))$out[]=['name'=>$name,'size'=>filesize($dir.'/'.$name)];
    usort($out,static fn($a,$b)=>strcmp($b['name'],$a['name']));
    return $out;
}
function put_setting(string $key,string $value): void { query('INSERT OR REPLACE INTO settings(key,value) VALUES(:key,:value)',['key'=>$key,'value'=>$value]); }
function trim_auto_backups(): void { foreach(array_slice(auto_backup_list(),auto_backup_retention()) as $old)unlink(PRIVATE_DIR.'/backups/'.$old['name']); }
function run_auto_backup(): bool {
    $schedule=auto_backup_schedule();if($schedule==='off')return false;
    $now=new DateTimeImmutable('now');
    $period=$schedule.':'.$now->format(match($schedule){'weekly'=>'o-W','monthly'=>'Y-m',default=>'Y-m-d'});
    if(setting('auto_backup_last_period')===$period)return false;
    $lock=fopen(PRIVATE_DIR.'/auto-backup.lock','c');
    if(!$lock)return false;
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return false;}
    try{
        if(setting('auto_backup_last_period')===$period)return false;
        $dir=PRIVATE_DIR.'/backups';if(!is_dir($dir))mkdir($dir,0700,true);
        $zip=make_backup();$name='auto-'.$now->format('Ymd-His-u').'.zip';
        if(!rename($zip,$dir.'/'.$name)){unlink($zip);throw new RuntimeException(t('保存失败，请稍后重试。'));}
        put_setting('auto_backup_last_period',$period);
        put_setting('auto_backup_last_time',$now->format('c'));
        put_setting('auto_backup_error','');
        trim_auto_backups();
        return true;
    }catch(Throwable $error){put_setting('auto_backup_error',date('c'));error_log('Automatic backup: '.$error->getMessage());return false;}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
