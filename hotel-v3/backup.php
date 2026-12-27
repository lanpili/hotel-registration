<?php
declare(strict_types=1);

require_once __DIR__.'/uploads.php';
require_once __DIR__.'/backup_crypto.php';
require_once __DIR__.'/backup_transfer.php';
require_once __DIR__.'/backup_panel.php';

const BACKUP_MIB = 1048576;
const BACKUP_TOTAL = 512 * BACKUP_MIB;
const BACKUP_DB = 64 * BACKUP_MIB;
const BACKUP_DOCUMENT = 10 * BACKUP_MIB;
const BACKUP_MAX_FILES = 50000;
// Allow for ZIP headers, incompressible data and legacy HBK uploads.
const BACKUP_TRANSPORT = 544 * BACKUP_MIB;
const BACKUP_DOCUMENTS = 'SELECT f.stored_name,f.size,b.hotel_id,h.folder_key FROM files f
    JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id JOIN hotels h ON h.id=b.hotel_id
    UNION ALL SELECT f.stored_name,f.size,i.hotel_id,h.folder_key FROM party_files f
    JOIN invitations i ON i.id=f.invitation_id JOIN hotels h ON h.id=i.hotel_id';

function backup_text(string $zh,string $ja,string $en): string {
    global $lang;
    return match($lang){'ja'=>$ja,'en'=>$en,default=>$zh};
}
function backup_invalid(): RuntimeException { return new RuntimeException(t('输入内容过长或格式错误。')); }
function backup_failure(): RuntimeException { return new RuntimeException(t('保存失败，请稍后重试。')); }
function backup_temp(): string {
    $path=@tempnam(PRIVATE_DIR,'bk-');
    if(!$path)throw backup_failure();
    if(dirname($path)!==realpath(PRIVATE_DIR)||!chmod($path,0600)){
        unlink($path);
        throw backup_failure();
    }
    return $path;
}
function backup_paths(array $file): array {
    $folder=preg_replace('/[^\p{L}\p{N}_-]/u','-',(string)$file['folder_key']);
    $name=$file['stored_name'];
    if(!$folder && $folder!=='0'||strlen($folder)>255||!is_string($name)||
        !preg_match('/\A\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)\z/',$name)||
        !is_int($file['size'])||$file['size']<1||$file['size']>BACKUP_DOCUMENT||$file['hotel_id']<1)throw backup_invalid();
    $dir=FILE_DIR.'/'.$folder;
    if(is_link(FILE_DIR)||is_link($dir)||is_link($dir.'/'.$name))throw backup_invalid();
    return ['files/'.$file['hotel_id'].'/'.$folder.'/'.$name,$dir.'/'.$name];
}

function backup_upload_limit(): int {
    if(!ini_get('file_uploads')||(int)ini_get('max_file_uploads')<1)return 0;
    $post=ini_bytes((string)ini_get('post_max_size'));
    $upload=ini_bytes((string)ini_get('upload_max_filesize'));
    // Each request carries one file plus CSRF, form fields and multipart headers.
    return min(BACKUP_TRANSPORT,$upload>0?$upload:BACKUP_TRANSPORT,$post>0?max(0,$post-16384):BACKUP_TRANSPORT);
}
// Explicitly portable preferences only. Never inherit site URLs, credentials or job state.
const BACKUP_LOCAL_SETTINGS = "key NOT IN ('system_name','default_hotel_id','auto_backup_schedule','auto_backup_retention')
    AND NOT (key GLOB 'default_room_[0-9]*' AND substr(key,14) NOT GLOB '*[^0-9]*')";
function backup_manifest(): string {
    return json_encode(['application'=>APP_APPLICATION,'format'=>3,'app_version'=>APP_VERSION,'schema_version'=>APP_SCHEMA_VERSION,'created_at'=>date('c')],JSON_THROW_ON_ERROR);
}
function backup_capacity(): array {
    global $db;
    $bytes=$db->querySingle('PRAGMA page_count')*$db->querySingle('PRAGMA page_size');
    $docs=$db->querySingle('SELECT COUNT(*) n,COALESCE(SUM(size),0) bytes,MIN(size) smallest,MAX(size) largest FROM (SELECT size FROM files UNION ALL SELECT size FROM party_files)',true);
    $total=$bytes+$docs['bytes']+strlen(backup_manifest());
    $free=@disk_free_space(PRIVATE_DIR);
    $needed=$total+$bytes+1024*$docs['n']+16*BACKUP_MIB;
    $ok=$total<=BACKUP_TOTAL&&$bytes<=BACKUP_DB&&$docs['n']<=BACKUP_MAX_FILES&&
        (!$docs['n']||($docs['smallest']>=1&&$docs['largest']<=BACKUP_DOCUMENT))&&($free===false||$free>=$needed);
    $warn=!$ok||$total>=BACKUP_TOTAL*.8||$bytes>=BACKUP_DB*.8||$docs['n']>=BACKUP_MAX_FILES*.8||$free===false||$free<2*$needed;
    return ['db'=>$bytes,'total'=>$total,'files'=>$docs['n'],'upload'=>backup_upload_limit(),'free'=>$free,
        'needed'=>$needed,'ok'=>$ok,'warn'=>$warn];
}
function backup_limit_error(): RuntimeException {
    return new RuntimeException(backup_text('超出备份上限或磁盘空间不足。请检查容量。','バックアップ上限を超えたか、空き容量が不足しています。','Backup limit exceeded or insufficient disk space. Check capacity.'));
}

function make_backup(): string {
    global $db;
    $db->exec('BEGIN IMMEDIATE');
    try{
        $path=backup_locked();
        $db->exec('COMMIT');
        return $path;
    }catch(Throwable $error){
        if(isset($path))unlink($path);
        $db->exec('ROLLBACK');
        throw $error;
    }
}

// Hold the writer lock until libzip has finished reading the documents.
function backup_locked(): string {
    global $db;
    if(!class_exists('ZipArchive'))throw new RuntimeException(t('请稍后再试。').' (PHP ZIP extension)');
    $capacity=backup_capacity();
    if(!$capacity['ok'])throw backup_limit_error();
    $zipPath=backup_temp();
    try{
        $snapshot=backup_temp();
        $dest=new SQLite3($snapshot);
        $source=new SQLite3(DB_FILE,SQLITE3_OPEN_READONLY);
        try{
            $dest->enableExceptions(true);
            if(!$source->backup($dest))throw backup_failure();
            if(filesize($snapshot)!==$capacity['db'])throw backup_limit_error();
            // VACUUM removes deleted credentials from free pages and indexes too.
            $dest->exec("DROP TABLE IF EXISTS hostex_dirty;
                DROP TABLE IF EXISTS attendance_log; DROP TABLE IF EXISTS attendance_keys;
                DELETE FROM login_throttle; DELETE FROM integration_tokens; DELETE FROM integration_rate;
                DELETE FROM settings WHERE ".BACKUP_LOCAL_SETTINGS."; VACUUM");
        }finally{$source->close();$dest->close();}
        clearstatcache(true,$snapshot);
        if(filesize($snapshot)>BACKUP_DB)throw backup_limit_error();
        $zip=new ZipArchive();
        if($zip->open($zipPath,ZipArchive::OVERWRITE)!==true||!$zip->addFile($snapshot,'hotel.sqlite'))throw backup_failure();
        $files=$db->query(BACKUP_DOCUMENTS);
        while($file=$files->fetchArray(SQLITE3_ASSOC)){
            [$entry,$path]=backup_paths($file);
            if(!is_file($path)||filesize($path)!==$file['size']||!$zip->addFile($path,$entry))throw backup_failure();
        }
        if($zip->numFiles!==1+$capacity['files'])throw backup_invalid();
        $manifest=backup_manifest();
        if(!$zip->addFromString('manifest.json',$manifest)||!$zip->close())throw backup_failure();
        clearstatcache(true,$zipPath);
        if(filesize($zipPath)>BACKUP_TRANSPORT-BACKUP_MIB)throw backup_limit_error();
        unlink($snapshot);unset($snapshot);
        backup_inspect($zipPath);
        return $zipPath;
    }catch(Throwable $error){
        unset($zip);
        if(is_file($zipPath))unlink($zipPath);
        throw $error;
    }finally{if(isset($snapshot))unlink($snapshot);}
}

const BACKUP_TABLES = ['settings','admins','hotels','invitations','bookings','guests','files','integration_tokens',
    'integration_rate','integration_changes','party_forms','party_files','party_history'];

function backup_upload(array $upload): string {
    $tmp=$upload['tmp_name']??null;
    if(($upload['error']??null)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_uploaded_file($tmp)||
        !filesize($tmp)||filesize($tmp)>backup_upload_limit())throw new RuntimeException(t('上传失败，请重新选择文件。'));
    return $tmp;
}
function restore_backup(array $upload): never { backup_preview_upload($upload); }

// Enforce all central-directory limits before decompressing even the manifest.
function backup_entries(ZipArchive $zip): int {
    if($zip->numFiles<2||$zip->numFiles>BACKUP_MAX_FILES+2)throw backup_invalid();
    $seen=[];$total=0;
    for($i=0;$i<$zip->numFiles;$i++){
        $stat=$zip->statIndex($i);
        if(!$stat||!is_int($stat['size'])||$stat['size']<1||($stat['encryption_method']??0)!==0)throw backup_invalid();
        $name=$stat['name'];
        $limit=match($name){
            'hotel.sqlite'=>BACKUP_DB,'manifest.json'=>BACKUP_MIB,
            default=>strlen($name)<=350&&preg_match('~\Afiles/[1-9]\d*/[\p{L}\p{N}_-]+/\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)\z~u',$name)?BACKUP_DOCUMENT:0
        };
        if(isset($seen[$name])||$stat['size']>$limit||($total+=$stat['size'])>BACKUP_TOTAL)throw backup_invalid();
        $seen[$name]=true;
    }
    if(!isset($seen['hotel.sqlite'],$seen['manifest.json']))throw backup_invalid();
    return $total;
}

// PHP 8.1: getStream(name) works after duplicate names have been ruled out.
function backup_copy_entry(ZipArchive $zip,string $entry,$out=null,?string $compare=null): void {
    $stat=$zip->statName($entry);
    $in=$zip->getStream($entry);
    if(!$stat||!$in)throw backup_invalid();
    $crc=hash_init('crc32b');
    if($compare!==null)$hash=hash_init('sha256');
    $left=$stat['size'];
    try{
        while($left>0){
            $data=@fread($in,min($left,262144));
            if($data===false||$data==='')throw backup_invalid();
            $left-=strlen($data);
            hash_update($crc,$data);
            if(isset($hash))hash_update($hash,$data);
            if($out!==null&&fwrite($out,$data)!==strlen($data))throw backup_failure();
        }
        if(@fread($in,1)!==''||hash_final($crc)!==sprintf('%08x',$stat['crc']))throw backup_invalid();
        if(isset($hash)&&hash_final($hash)!==hash_file('sha256',$compare))throw backup_invalid();
    }finally{fclose($in);}
}
function backup_validate_db(SQLite3 $check,int $version): void {
    $check->enableExceptions(true);
    $check->exec('PRAGMA trusted_schema=OFF; PRAGMA foreign_keys=ON; PRAGMA max_page_count=65536');
    if($check->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('trigger','view') OR upper(sql) LIKE 'CREATE VIRTUAL TABLE%'")||
        $check->querySingle('PRAGMA integrity_check')!=='ok'||$check->query('PRAGMA foreign_key_check')->fetchArray()||
        $check->querySingle("SELECT value FROM app_meta WHERE key='application'")!==APP_APPLICATION||
        $check->querySingle("SELECT value FROM app_meta WHERE key='schema_version'")!==(string)$version)throw backup_invalid();
    if($version<APP_SCHEMA_VERSION){
        run_v3_schema_migrations($check,$version,APP_SCHEMA_VERSION,v3_schema_migrations());
        if($check->querySingle('PRAGMA integrity_check')!=='ok'||$check->query('PRAGMA foreign_key_check')->fetchArray()||
            $check->querySingle('PRAGMA page_size')*$check->querySingle('PRAGMA page_count')>BACKUP_DB)throw backup_invalid();
    }
    // Validate audit history separately; never overwrite local audit or login throttling.
    $expected=array_merge(BACKUP_TABLES,['app_meta','login_throttle','reference_counters','admin_audit']);
    sort($expected);
    $tables=$check->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT GLOB 'sqlite_*' ORDER BY name");
    foreach($expected as $table){
        if(($tables->fetchArray(SQLITE3_NUM)[0]??null)!==$table)throw backup_invalid();
        $columns=$check->query('PRAGMA table_xinfo('.$table.')');
        foreach(rows('PRAGMA table_info('.$table.')') as $column){
            $actual=$columns->fetchArray(SQLITE3_ASSOC);
            if(!$actual||$actual['hidden']||$actual['name']!==$column['name'])throw backup_invalid();
        }
        if($columns->fetchArray())throw backup_invalid();
    }
    if($tables->fetchArray()||!$check->querySingle('SELECT 1 FROM admins LIMIT 1'))throw backup_invalid();
    $counters=$check->query('SELECT day,last_number FROM reference_counters');
    while($counter=$counters->fetchArray(SQLITE3_ASSOC)){
        if(!preg_match('/\A\d{8}\z/',(string)$counter['day'])||!is_int($counter['last_number'])||$counter['last_number']<0)throw backup_invalid();
    }
}

function backup_documents(ZipArchive $zip,SQLite3 $check,?array &$created=null): void {
    $files=$check->query(BACKUP_DOCUMENTS);
    $count=0;
    while($file=$files->fetchArray(SQLITE3_ASSOC)){
        [$entry,$target]=backup_paths($file);
        if(($zip->statName($entry)['size']??null)!==$file['size']||++$count>$zip->numFiles-2)throw backup_invalid();
        if(is_file($target)){
            backup_copy_entry($zip,$entry,null,$target);
        }elseif($created===null){
            backup_copy_entry($zip,$entry);
        }else{
            $dir=dirname($target);
            if(!is_dir($dir)&&!mkdir($dir,0700,true))throw backup_failure();
            $out=fopen($target,'xb');
            if(!$out)throw backup_failure();
            $created[]=$target;
            try{backup_copy_entry($zip,$entry,$out);if(!fflush($out))throw backup_failure();}
            finally{fclose($out);}
        }
    }
    if($count!==$zip->numFiles-2||$count!==$check->querySingle('SELECT (SELECT count(*) FROM files)+(SELECT count(*) FROM party_files)'))throw backup_invalid();
}

function backup_restore_path(string $path): void { backup_inspect($path,true); }
function backup_inspect(string $path,bool $restore=false): array {
    if(is_link($path)||!is_file($path)||!filesize($path)||filesize($path)>BACKUP_TRANSPORT)throw backup_invalid();
    $zip=new ZipArchive();
    if($zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw backup_invalid();
    try{
        $total=backup_entries($zip);
        backup_copy_entry($zip,'manifest.json');
        $manifest=json_decode($zip->getFromName('manifest.json',BACKUP_MIB)?:'',true,8);
        $version=$manifest['schema_version']??null;
        if(($manifest['application']??null)!==APP_APPLICATION||($manifest['format']??null)!==3||
            !is_int($version)||$version<1||$version>APP_SCHEMA_VERSION)throw backup_invalid();
        $snapshot=backup_temp();
        $out=fopen($snapshot,'wb');
        if(!$out)throw backup_failure();
        try{backup_copy_entry($zip,'hotel.sqlite',$out);if(!fflush($out))throw backup_failure();}
        finally{fclose($out);}
        if(file_get_contents($snapshot,false,null,0,16)!=="SQLite format 3\0")throw backup_invalid();
        $check=new SQLite3($snapshot,SQLITE3_OPEN_READWRITE);
        backup_validate_db($check,$version);
        backup_documents($zip,$check);
        $release=$manifest['app_version']??'';
        $date=$manifest['created_at']??'';
        if(!is_string($release)||($release!==''&&!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/',$release))||
            !is_string($date)||($date!==''&&(!($parsed=DateTimeImmutable::createFromFormat(DATE_ATOM,$date))||$parsed->format(DATE_ATOM)!==$date)))throw backup_invalid();
        $info=['created_at'=>$date,'version'=>$release,'hotels'=>$check->querySingle('SELECT count(*) FROM hotels'),
            'records'=>$check->querySingle('SELECT count(*) FROM bookings')];
        if($restore)backup_apply($zip,$check,$snapshot,$total,$release!=='');
        return $info+['total'=>$total,'files'=>$zip->numFiles-2,'schema'=>$version];
    }finally{
        if(isset($check))$check->close();
        $zip->close();
        if(isset($snapshot))unlink($snapshot);
    }
}

function backup_directory(): string {
    $dir=PRIVATE_DIR.'/backups';
    if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir)))throw backup_failure();
    return $dir;
}
function backup_apply(ZipArchive $zip,SQLite3 $check,string $snapshot,int $total,bool $portable): void {
    // Destination credentials live outside the archive. Never let an active
    // worker publish restored reservations under a different site's mappings.
    require_once __DIR__.'/integration.php';
    require_once __DIR__.'/hostex.php';
    $dir=hx_dir(false);
    $lock=null;
    try{
        if($dir!==null){
            $lock=@fopen($dir.'/admin.lock','c');
            if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)||hx_config()['enabled']){
                throw new RuntimeException(backup_text('请先停用 Hostex，恢复后重新授权。','Hostex を停止し、復元後に再認証してください。','Disable Hostex before restoring, then reconnect it.'));
            }
        }
        backup_replace($zip,$check,$snapshot,$total,$portable);
    }finally{if($lock)fclose($lock);}
}
function backup_replace(ZipArchive $zip,SQLite3 $check,string $snapshot,int $total,bool $portable): void {
    global $db;
    $newFiles=[];
    query('ATTACH DATABASE :path AS restored',['path'=>$snapshot])->finalize();
    try{
        $db->exec('BEGIN IMMEDIATE');
        try{
            $space=backup_capacity();
            if($space['free']!==false&&$space['free']<$space['needed']+$total+$space['db'])throw backup_limit_error();
            // No intervening write can be lost between the rollback copy and replacement.
            $dir=backup_directory();
            $before=backup_locked();
            if(!rename($before,$dir.'/before-restore-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.zip')){
                unlink($before);
                throw backup_failure();
            }
            backup_documents($zip,$check,$newFiles);
            // Preserve the destination audit trail. Import history only on an empty site.
            if(!$db->querySingle('SELECT 1 FROM main.hotels LIMIT 1')&&!$db->querySingle('SELECT 1 FROM main.bookings LIMIT 1')){
                $audit='occurred_at,admin_id,operator,action,hotel_id,subject,outcome';
                $db->exec("INSERT INTO main.admin_audit($audit) SELECT $audit FROM restored.admin_audit ORDER BY id");
            }
            foreach(array_reverse(BACKUP_TABLES) as $table)$db->exec('DELETE FROM main.'.$table);
            foreach(BACKUP_TABLES as $table){
                if(in_array($table,['integration_tokens','integration_rate'],true))continue;
                $columns=array_column(rows('PRAGMA main.table_info('.$table.')'),'name');
                if($table==='invitations'){
                    // Legacy snapshots contain !id placeholders. Portable links contain
                    // only a relative token; the destination supplies the origin/path.
                    $db->createFunction('backup_token',static fn($token)=>
                        $portable&&is_string($token)&&invitation_token_validity($token)?$token:
                        strtr(base64_encode(random_bytes(12)),'+/','-_'),1);
                    $columns[array_search('token',$columns,true)]='backup_token(token)';
                }
                $db->exec('INSERT INTO main.'.$table.' SELECT '.implode(',',$columns).' FROM restored.'.$table);
            }
            // Never replay pre-restore dirty IDs or synthetic restore changes.
            if ($db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type='table' AND name='hostex_dirty'")) {
                $db->exec('DELETE FROM main.hostex_dirty');
            }
            if ($db->querySingle("SELECT 1 FROM sqlite_temp_master WHERE type='table' AND name='hx_changed'")) {
                $db->exec('DELETE FROM temp.hx_changed');
            }
            if ($db->querySingle("SELECT 1 FROM main.sqlite_master WHERE type='table' AND name='attendance_keys'")) {
                $db->exec("UPDATE main.attendance_keys SET revoked_at=strftime('%s','now') WHERE revoked_at IS NULL");
            }
            $db->exec('DELETE FROM main.settings WHERE '.BACKUP_LOCAL_SETTINGS);
            $merge=' ON CONFLICT(day) DO UPDATE SET last_number=MAX(last_number,excluded.last_number)';
            $db->exec('INSERT INTO main.reference_counters(day,last_number) SELECT day,last_number FROM restored.reference_counters WHERE true'.$merge);
            $refs=$db->query('SELECT reference FROM main.bookings');
            while($row=$refs->fetchArray(SQLITE3_NUM)){
                if(preg_match('/\A(\d{8})-(\d{3,})\z/',$row[0],$matches)){
                    query('INSERT INTO main.reference_counters(day,last_number) VALUES(:day,:number)'.$merge,['day'=>$matches[1],'number'=>(int)$matches[2]]);
                }
            }
            $db->exec('COMMIT');
        }catch(Throwable $error){
            $db->exec('ROLLBACK');
            foreach($newFiles as $path)unlink($path);
            throw $error;
        }
    }finally{
        // A DETACH error after COMMIT must never undo committed documents.
        try{$db->exec('DETACH DATABASE restored');}catch(Throwable $ignored){error_log('Backup: detach failed');}
    }
}