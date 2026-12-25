<?php
const UPDATE_MAX_ZIP = 10 * 1024 * 1024;
const UPDATE_MAX_CONTENT = 30 * 1024 * 1024;
const UPDATE_PACKAGE_FORMAT = 3;

function invalid_update(): RuntimeException {
    return new RuntimeException(t('更新包格式无效或文件校验失败。'));
}

function update_allowed_path(string $path): bool {
    if(in_array($path,['recovery.php','runtime_guard.php','update-key.pem','diagnostics.php'],true))return false;
    return preg_match('~\A(?:[a-z][a-z0-9_-]*\.php|README\.md|assets/[a-zA-Z0-9_-]+\.(?:js|css|svg|png|jpg|webp|ico)|api/v1/registrations\.php|api/v1/\.htaccess)\z~',$path)===1;
}
function update_directory(): string {
    $root=PRIVATE_DIR.'/updates';
    foreach([$root,$root.'/staging',$root.'/backups'] as $dir)if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
    return $root;
}
function update_json_write(string $path,array $data): void {
    $raw=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    if(file_put_contents($path,$raw,LOCK_EX)===false)throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
}
function update_recovery_key(): string {
    $path=update_directory().'/recovery-key.txt';
    if(!is_file($path)){
        $handle=fopen($path,'x');
        if($handle){fwrite($handle,bin2hex(random_bytes(24)));fclose($handle);chmod($path,0600);}
    }
    $key=trim((string)file_get_contents($path));
    if(!preg_match('/\A[a-f0-9]{48}\z/',$key))throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
    return $key;
}
function update_target(string $path): string {
    if(!update_allowed_path($path))throw invalid_update();
    $target=__DIR__.'/'.$path;
    $base=realpath(__DIR__);$parent=realpath(dirname($target));
    if($parent===false || ($parent!==$base && $parent!==realpath(__DIR__.'/assets') && $parent!==$base.DIRECTORY_SEPARATOR.'api'.DIRECTORY_SEPARATOR.'v1') || is_link(dirname($target)) || is_link($target) || (file_exists($target)&&!is_file($target)))throw invalid_update();
    return $target;
}
function prepare_update(array $upload): array {
    unset($_SESSION['update_stage']);
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']??''))throw new RuntimeException(t('更新包上传失败，最大10MB。'));
    return stage_update_zip($upload['tmp_name']);
}
function stage_update_zip(string $archive,?array $expectedRelease=null): array {
    unset($_SESSION['update_stage']);
    if(!class_exists('ZipArchive'))throw new RuntimeException(t('更新需要ZIP组件。'));
    $size=filesize($archive);
    if(!$size||$size>UPDATE_MAX_ZIP)throw new RuntimeException(t('更新包上传失败，最大10MB。'));
    $zip=new ZipArchive();
    if($zip->open($archive)!==true)throw invalid_update();
    try{
        $stageId=bin2hex(random_bytes(16));$stage=update_directory().'/staging/'.$stageId;
        $manifestStat=$zip->statName('manifest.json');
        if(!$manifestStat||$manifestStat['size']>128*1024)throw invalid_update();
        $raw=$zip->getFromName('manifest.json');
        if($raw===false)throw invalid_update();
        $manifest=json_decode($raw,true,32);
        if(!is_array($manifest)||($manifest['application']??'')!==APP_APPLICATION||($manifest['format']??null)!==UPDATE_PACKAGE_FORMAT||!is_array($manifest['files']??null)||count($manifest['files'])>200||!is_string($manifest['version']??null)||!preg_match('/\A\d+\.\d+\.\d+\z/',$manifest['version'])||!is_string($manifest['min_php']??null)||!preg_match('/\A\d+\.\d+(?:\.\d+)?\z/',$manifest['min_php']))throw invalid_update();
        if($expectedRelease!==null&&($manifest['version']!==$expectedRelease['version']||$manifest['min_php']!==$expectedRelease['min_php']))throw invalid_update();
        if(version_compare(PHP_VERSION,$manifest['min_php'],'<'))throw new RuntimeException(t('服务器PHP版本不满足更新要求。').' (PHP '.PHP_VERSION.' < '.$manifest['min_php'].')');
        if(version_compare($manifest['version'],APP_VERSION,'<'))throw new RuntimeException(t('不能安装更旧的版本。'));
        foreach(['app.php','admin.php','index.php','submit.php','version.php','schema_migrations.php','registration_tokens.php','updater.php','integration.php','integration_worker.php','delivery.php','api/v1/registrations.php','api/v1/.htaccess'] as $required)if(!isset($manifest['files'][$required]))throw new RuntimeException(t('更新包缺少必要文件。'));
        $expected=['manifest.json'=>true];$total=0;
        foreach($manifest['files'] as $path=>$info){
            if(!is_string($path)||!update_allowed_path($path)||!is_array($info)||!is_int($info['size']??null)||$info['size']<1||$info['size']>5*1024*1024||!is_string($info['sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$info['sha256']))throw invalid_update();
            $target=update_target($path);
            if((file_exists($target)&&!is_writable($target))||!is_writable(dirname($target)))throw new RuntimeException(t('程序文件不可写，请检查服务器权限。'));
            $total+=$info['size'];$expected['payload/'.$path]=true;
        }
        if($total>UPDATE_MAX_CONTENT || $zip->numFiles!==count($expected))throw invalid_update();
        $seen=[];
        for($i=0;$i<$zip->numFiles;$i++){
            $stat=$zip->statIndex($i);if(!$stat)throw invalid_update();
            $name=$stat['name'];$lower=strtolower($name);
            if(!isset($expected[$name])||isset($seen[$lower]))throw invalid_update();
            $seen[$lower]=true;
            if($zip->getExternalAttributesIndex($i,$opsys,$attributes)&&$opsys===ZipArchive::OPSYS_UNIX&&(($attributes>>16)&0170000)===0120000)throw invalid_update();
        }
        if(!mkdir($stage,0700))throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
        foreach($manifest['files'] as $path=>$info){
            $stat=$zip->statName('payload/'.$path);
            if(!$stat||$stat['size']!==$info['size'])throw invalid_update();
            $contents=$zip->getFromName('payload/'.$path);
            if($contents===false||strlen($contents)!==$info['size']||!hash_equals($info['sha256'],hash('sha256',$contents)))throw invalid_update();
            if(str_ends_with($path,'.php')){
                try{token_get_all($contents,TOKEN_PARSE);}catch(ParseError $error){throw new RuntimeException(t('更新包包含不兼容的程序文件。'));}
            }
            $dest=$stage.'/'.$path;if(!is_dir(dirname($dest)))mkdir(dirname($dest),0700,true);
            if(file_put_contents($dest,$contents)===false)throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
        }
        $versionContents=file_get_contents($stage.'/version.php');
        if(!preg_match('/const\s+APP_VERSION\s*=\s*[\'"]'.preg_quote($manifest['version'],'/').'[\'"]\s*;/',$versionContents))throw invalid_update();
        update_json_write($stage.'/manifest.json',$manifest);
        $_SESSION['update_stage']=$stageId;
        return $manifest;
    }finally{$zip->close();}
}
function pending_update(): ?array {
    $id=$_SESSION['update_stage']??'';
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/',$id))return null;
    $path=update_directory().'/staging/'.$id.'/manifest.json';
    if(!is_file($path)||filemtime($path)<time()-3600)return null;
    $manifest=json_decode(file_get_contents($path),true);
    if(($manifest['format']??null)!==UPDATE_PACKAGE_FORMAT||!is_string($manifest['version']??null)||version_compare($manifest['version'],APP_VERSION,'<'))return null;
    return $manifest;
}
function update_replace(string $target,string $source,int $mode=0644): void {
    $temp=tempnam(update_directory().'/staging','swap-');
    try{
        if(!copy($source,$temp))throw new RuntimeException(t('程序文件不可写，请检查服务器权限。'));
        chmod($temp,$mode);
        if(!rename($temp,$target))throw new RuntimeException(t('程序文件不可写，请检查服务器权限。'));
        if(function_exists('opcache_invalidate'))opcache_invalidate($target,true);
    }finally{if(is_file($temp))unlink($temp);}
}
function install_pending_update(): string {
    global $hotelRuntimeLock;
    $manifest=pending_update();if(!$manifest)throw new RuntimeException(t('更新预览已过期，请重新上传。'));
    $stage=update_directory().'/staging/'.$_SESSION['update_stage'];
    foreach($manifest['files'] as $path=>$info){update_target($path);if(!is_file($stage.'/'.$path)||!hash_equals($info['sha256'],hash_file('sha256',$stage.'/'.$path)))throw invalid_update();}
    if(!$hotelRuntimeLock)throw new RuntimeException(t('系统正在处理其他请求，请稍后更新。'));
    if(!flock($hotelRuntimeLock,LOCK_EX|LOCK_NB)){
        // Some systems release the shared lock during a failed upgrade.
        flock($hotelRuntimeLock,LOCK_SH);
        throw new RuntimeException(t('系统正在处理其他请求，请稍后更新。'));
    }
    $backupId='pre-update-'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
    $backup=update_directory().'/backups/'.$backupId;
    $journal=['version'=>APP_VERSION,'new_version'=>$manifest['version'],'created_at'=>date('c'),'files'=>[],'state'=>'prepared'];$started=false;
    try{
        if(!mkdir($backup,0700))throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
        foreach($manifest['files'] as $path=>$info){
            $target=update_target($path);$exists=is_file($target);$mode=$exists?(fileperms($target)&0777):0644;
            $journal['files'][$path]=['existed'=>$exists,'mode'=>$mode,'sha256'=>$exists?hash_file('sha256',$target):null];
            if($exists){$dest=$backup.'/'.$path;if(!is_dir(dirname($dest)))mkdir(dirname($dest),0700,true);if(!copy($target,$dest))throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));}
        }
        update_json_write($backup.'/journal.json',$journal);
        update_recovery_key();
        update_json_write(PRIVATE_DIR.'/update-maintenance.json',['backup'=>$backupId]);$started=true;
        // Version is replaced last; protected runtime guard and recovery script stay untouched.
        $paths=array_keys($manifest['files']);usort($paths,static fn($a,$b)=>($a==='version.php'?1:0)<=>($b==='version.php'?1:0));
        foreach($paths as $path)update_replace(update_target($path),$stage.'/'.$path,$journal['files'][$path]['mode']);
        $journal['state']='installed';update_json_write($backup.'/journal.json',$journal);
        unlink(PRIVATE_DIR.'/update-maintenance.json');$started=false;
        unset($_SESSION['update_stage']);
        return $manifest['version'];
    }catch(Throwable $error){
        if($started){
            try{
                foreach($journal['files'] as $path=>$info){$target=update_target($path);if($info['existed'])update_replace($target,$backup.'/'.$path,$info['mode']);elseif(is_file($target))unlink($target);}
                $journal['state']='rolled-back';update_json_write($backup.'/journal.json',$journal);
                unlink(PRIVATE_DIR.'/update-maintenance.json');$started=false;
            }catch(Throwable $rollback){error_log('Update rollback: '.$rollback->getMessage());throw new RuntimeException(t('自动恢复未完成，请使用独立恢复入口。'));}
        }
        throw $error;
    }finally{flock($hotelRuntimeLock,LOCK_SH);}
}
