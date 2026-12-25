<?php
function make_backup(): string {
    global $db;
    if(!class_exists('ZipArchive'))throw new RuntimeException(t('请稍后再试。').' (PHP ZIP extension)');
    $zipPath=tempnam(PRIVATE_DIR,'backup-');$snapshot=tempnam(PRIVATE_DIR,'snapshot-');$locked=false;
    try{
        $db->exec('BEGIN IMMEDIATE');$locked=true;
        $dest=new SQLite3($snapshot);$source=new SQLite3(DB_FILE,SQLITE3_OPEN_READONLY);
        try{if(!$source->backup($dest))throw new RuntimeException(t('保存失败，请稍后重试。'));}
        finally{$source->close();$dest->close();}
        $zip=new ZipArchive();
        if($zip->open($zipPath,ZipArchive::OVERWRITE)!==true)throw new RuntimeException(t('保存失败，请稍后重试。'));
        $zip->addFile($snapshot,'hotel.sqlite');
        foreach(rows('SELECT f.stored_name,g.booking_id,b.hotel_id,h.folder_key FROM files f JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id JOIN hotels h ON h.id=b.hotel_id') as $file){
            $path=guest_file_path((string)$file['stored_name'],(int)$file['booking_id']);
            if(!is_file($path))throw new RuntimeException(t('上传失败，请重新选择文件。').' (missing backup file)');
            $folder=preg_replace('/[^\p{L}\p{N}_-]/u','-',(string)$file['folder_key']);
            $zip->addFile($path,'files/'.(int)$file['hotel_id'].'/'.$folder.'/'.$file['stored_name']);
        }
        $schemaVersion=(int)$db->querySingle("SELECT value FROM app_meta WHERE key='schema_version'");
        $zip->addFromString('manifest.json',json_encode(['application'=>APP_APPLICATION,'format'=>3,'schema_version'=>$schemaVersion,'created_at'=>date('c')],JSON_UNESCAPED_UNICODE));
        if(!$zip->close())throw new RuntimeException(t('保存失败，请稍后重试。'));
        $db->exec('COMMIT');$locked=false;unlink($snapshot);return $zipPath;
    }catch(Throwable $error){if($locked)$db->exec('ROLLBACK');foreach([$zipPath,$snapshot] as $path)if(is_file($path))unlink($path);throw $error;}
}

function restore_backup(array $upload): void {
    global $db;
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name']??''))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    $zip=new ZipArchive();if($zip->open($upload['tmp_name'])!==true)throw new RuntimeException(t('输入内容过长或格式错误。'));
    $snapshot=tempnam(PRIVATE_DIR,'restore-');$newFiles=[];$attached=false;$transaction=false;
    try{
        $manifest=json_decode($zip->getFromName('manifest.json')?:'',true);
        if(!is_array($manifest))throw new RuntimeException(t('输入内容过长或格式错误。'));
        $backupSchemaVersion=$manifest['schema_version']??null;
        if(($manifest['application']??null)!==APP_APPLICATION||($manifest['format']??null)!==3||!is_int($backupSchemaVersion)||$backupSchemaVersion<1||$backupSchemaVersion>APP_SCHEMA_VERSION)throw new RuntimeException(t('输入内容过长或格式错误。'));
        $size=0;
        for($i=0;$i<$zip->numFiles;$i++){
            $stat=$zip->statIndex($i);$size+=$stat['size'];$name=$stat['name'];
            if(($name==='hotel.sqlite'&&$stat['size']>64*1024*1024)||($name==='manifest.json'&&$stat['size']>1024*1024)||(str_starts_with($name,'files/')&&$stat['size']>10*1024*1024))throw new RuntimeException(t('输入内容过长或格式错误。'));
            if($size>512*1024*1024||!preg_match('~^(hotel\.sqlite|manifest\.json|files/\d+/[\p{L}\p{N}_-]+/\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf))$~u',$name))throw new RuntimeException(t('输入内容过长或格式错误。'));
        }
        $data=$zip->getFromName('hotel.sqlite');
        if(!$data||substr($data,0,16)!=="SQLite format 3\0"||file_put_contents($snapshot,$data)!==strlen($data))throw new RuntimeException(t('输入内容过长或格式错误。'));
        $check=new SQLite3($snapshot);$check->enableExceptions(true);$check->exec('PRAGMA foreign_keys=ON');
        if($check->querySingle('PRAGMA integrity_check')!=='ok'||$check->query('PRAGMA foreign_key_check')->fetchArray())throw new RuntimeException(t('输入内容过长或格式错误。'));
        if((int)$check->querySingle("SELECT COUNT(*) FROM app_meta WHERE key='application' AND value='".APP_APPLICATION."'")!==1||(int)$check->querySingle("SELECT COUNT(*) FROM app_meta WHERE key='schema_version' AND value='".$backupSchemaVersion."'")!==1)throw new RuntimeException(t('输入内容过长或格式错误。'));
        if($backupSchemaVersion<APP_SCHEMA_VERSION){
            try{
                $steps=v3_schema_migrations();
                validate_v3_migration_path($backupSchemaVersion,APP_SCHEMA_VERSION,$steps);
                run_v3_schema_migrations($check,$backupSchemaVersion,APP_SCHEMA_VERSION,$steps);
            }catch(Throwable $error){throw new RuntimeException(t('输入内容过长或格式错误。'));}
            if($check->querySingle('PRAGMA integrity_check')!=='ok'||$check->query('PRAGMA foreign_key_check')->fetchArray())throw new RuntimeException(t('输入内容过长或格式错误。'));
        }
        $tables=['app_meta','settings','admins','hotels','bookings','guests','files','login_throttle','reference_counters','integration_tokens','integration_settings','integration_outbox','integration_revisions','integration_rate','integration_changes'];
        $tableRows=$check->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");$backupTables=[];
        while($table=$tableRows->fetchArray(SQLITE3_ASSOC))$backupTables[]=$table['name'];
        $expectedTables=$tables;sort($expectedTables);
        if($backupTables!==$expectedTables)throw new RuntimeException(t('输入内容过长或格式错误。'));
        $projections=[];$restoreTables=['settings','admins','hotels','bookings','guests','files','integration_tokens','integration_settings','integration_outbox','integration_revisions','integration_rate','integration_changes'];
        foreach($restoreTables as $table){
            $expected=array_column(rows('PRAGMA table_info('.$table.')'),'name');$columns=[];$result=$check->query('PRAGMA table_info('.$table.')');
            while($column=$result->fetchArray(SQLITE3_ASSOC))$columns[]=$column['name'];
            if($columns!==$expected)throw new RuntimeException(t('输入内容过长或格式错误。'));
            $projections[$table]=implode(',',$expected);
        }
        if((int)$check->querySingle('SELECT COUNT(*) FROM admins')<1)throw new RuntimeException(t('输入内容过长或格式错误。'));
        $counterRows=[];$counters=$check->query('SELECT day,last_number FROM reference_counters');
        while($counter=$counters->fetchArray(SQLITE3_ASSOC)){
            if(!preg_match('/\A\d{8}\z/',(string)$counter['day'])||!is_int($counter['last_number'])||$counter['last_number']<0)throw new RuntimeException(t('输入内容过长或格式错误。'));
            $counterRows[]=$counter;
        }
        $folderByHotel=[];$hotelRows=$check->query('SELECT id,folder_key FROM hotels');
        while($hotel=$hotelRows->fetchArray(SQLITE3_ASSOC))$folderByHotel[(int)$hotel['id']]=preg_replace('/[^\p{L}\p{N}_-]/u','-',(string)$hotel['folder_key']);
        $files=$check->query('SELECT f.stored_name,f.size,b.hotel_id FROM files f JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id');
        while($file=$files->fetchArray(SQLITE3_ASSOC)){
            $name=(string)$file['stored_name'];$hotelId=(int)$file['hotel_id'];$folder=$folderByHotel[$hotelId]??null;
            if($folder===null||!preg_match('/\A\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)\z/',$name))throw new RuntimeException(t('输入内容过长或格式错误。'));
            $contents=$zip->getFromName('files/'.$hotelId.'/'.$folder.'/'.$name);
            if($contents===false||strlen($contents)!==(int)$file['size'])throw new RuntimeException(t('输入内容过长或格式错误。'));
            $target=FILE_DIR.'/'.$folder.'/'.$name;
            if(!is_dir(dirname($target))&&!mkdir(dirname($target),0700,true))throw new RuntimeException(t('保存失败，请稍后重试。'));
            if(!is_file($target)){if(file_put_contents($target,$contents)!==strlen($contents))throw new RuntimeException(t('保存失败，请稍后重试。'));$newFiles[]=$target;}
            elseif(hash_file('sha256',$target)!==hash('sha256',$contents))throw new RuntimeException(t('输入内容过长或格式错误。'));
        }
        $check->close();$zip->close();
        $backup=make_backup();$backupDir=PRIVATE_DIR.'/backups';if(!is_dir($backupDir))mkdir($backupDir,0700,true);
        if(!rename($backup,$backupDir.'/before-restore-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.zip'))throw new RuntimeException(t('保存失败，请稍后重试。'));
        query('ATTACH DATABASE :path AS restored',['path'=>$snapshot]);$attached=true;
        $db->exec('BEGIN IMMEDIATE');$transaction=true;
        foreach(['integration_tokens','integration_settings','integration_outbox','integration_revisions','integration_rate','integration_changes','files','guests','bookings','admins','settings','hotels'] as $table)$db->exec('DELETE FROM main.'.$table);
        foreach($restoreTables as $table)$db->exec('INSERT INTO main.'.$table.' SELECT '.$projections[$table].' FROM restored.'.$table);
        $db->exec("DELETE FROM settings WHERE key LIKE 'integration_%'; DELETE FROM integration_tokens; DELETE FROM integration_outbox; DELETE FROM integration_rate");
        foreach(rows('SELECT reference FROM bookings') as $booking)if(preg_match('/\A(\d{8})-(\d{3,})\z/',$booking['reference'],$matches))$counterRows[]=['day'=>$matches[1],'last_number'=>(int)$matches[2]];
        foreach($counterRows as $counter)query('INSERT INTO reference_counters(day,last_number) VALUES(:day,:number) ON CONFLICT(day) DO UPDATE SET last_number=MAX(last_number,excluded.last_number)',['day'=>$counter['day'],'number'=>(int)$counter['last_number']]);
        $db->exec('COMMIT');$transaction=false;$db->exec('DETACH DATABASE restored');$attached=false;unlink($snapshot);
    }catch(Throwable $error){if($transaction)$db->exec('ROLLBACK');if($attached)$db->exec('DETACH DATABASE restored');foreach($newFiles as $path)if(is_file($path))unlink($path);if(is_file($snapshot))unlink($snapshot);throw $error;}
}
