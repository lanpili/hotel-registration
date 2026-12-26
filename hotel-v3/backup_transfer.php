<?php
declare(strict_types=1);

// One session-bound transfer at a time. The path never comes from a request.
const BACKUP_TTL = 3600;
function backup_gc(): void {
    foreach(glob(PRIVATE_DIR.'/{transfer-*,bk-*}',GLOB_BRACE)?:[] as $path){
        if(preg_match('/\A(?:transfer-[a-f0-9]{32}|bk-[a-zA-Z0-9]{6})\z/',basename($path))&&
            is_file($path)&&!is_link($path)&&@filemtime($path)<time()-BACKUP_TTL)@unlink($path);
    }
}
function backup_clear(): void {
    $state=$_SESSION['backup_transfer']??null;
    unset($_SESSION['backup_transfer']);
    if(isset($state['path'])&&is_file($state['path']))unlink($state['path']);
}
function backup_state(string $kind): array {
    $state=$_SESSION['backup_transfer']??null;
    if(!$state||$state['kind']!==$kind||$state['id']!==($_POST['id']??null)||
        !is_file($state['path'])||is_link($state['path'])||filemtime($state['path'])<time()-BACKUP_TTL)throw backup_invalid();
    return $state;
}
function backup_stage(string $path,string $kind,array $metadata): array {
    $id=bin2hex(random_bytes(16));
    $target=PRIVATE_DIR.'/transfer-'.$id;
    backup_clear();
    if(!rename($path,$target))throw backup_failure();
    return $_SESSION['backup_transfer']=['id'=>$id,'kind'=>$kind,'path'=>$target]+$metadata;
}
function backup_send(string $path,string $name,int $start,int $size): void {
    $stream=fopen($path,'rb');
    if(!$stream||fseek($stream,$start)!==0)throw backup_failure();
    if(function_exists('desk_log'))desk_log('download_backup');
    header('Content-Type: application/octet-stream');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    header('Content-Length: '.$size);
    try{stream_copy_to_stream($stream,fopen('php://output','wb'),$size);}
    finally{fclose($stream);}
}
function backup_password(): string {
    $pass=$_POST['passphrase']??'';
    if(!is_string($pass)||strlen($pass)>1024)throw backup_invalid();
    return $pass;
}
function backup_create(): void {
    $volume=$_POST['volume']??null;
    $mode=$_POST['encrypt']??null;
    if(!in_array($volume,['0','1','8','32','64'],true)||!in_array($mode,['0','1'],true))throw backup_invalid();
    $pass=backup_password();
    if(($mode==='1'&&(mb_strlen(trim($pass))<12||$pass!==($_POST['repeat']??null)))||
       ($mode==='0'&&($pass!==''||($_POST['repeat']??'')!==''))){
        throw new RuntimeException(backup_text('加密需要两次输入相同的至少 12 位密码；不加密请留空。','暗号化には同じパスワードを12文字以上で2回入力し、暗号化しない場合は空欄にしてください。','Enter the same password of at least 12 characters twice, or leave both fields empty for plain ZIP.'));
    }
    $path=make_backup();
    try{
        if($mode==='1'){
            $encrypted=backup_crypt($path,$pass,false);
            unlink($path);
            $path=$encrypted;
        }
        $ext=$mode==='1'?'hbk':'zip';
        $size=filesize($path);
        if(!$volume){
            ignore_user_abort(true);
            backup_send($path,'hotel-'.date('Ymd-His').'.'.$ext,0,$size);
        }else{
            $sha=hash_file('sha256',$path);
            if(!$sha)throw backup_failure();
            backup_stage($path,'export',['ext'=>$ext,'size'=>$size,'sha256'=>$sha,'part'=>(int)$volume*BACKUP_MIB]);
            if(function_exists('desk_log'))desk_log('backup_extra');
            header('Location: admin.php?view=backup#backup-transfer',true,303);
        }
    }finally{if(is_file($path))unlink($path);}
}
function backup_part(): void {
    $state=backup_state('export');
    $i=filter_var($_POST['index']??null,FILTER_VALIDATE_INT);
    $count=(int)ceil($state['size']/$state['part']);
    if(!$i||$i<1||$i>$count)throw backup_invalid();
    $start=($i-1)*$state['part'];
    $name=sprintf('hotel-%s.%s.%04d-of-%04d',$state['sha256'],$state['ext'],$i,$count);
    backup_send($state['path'],$name,$start,min($state['part'],$state['size']-$start));
}
function backup_chunk(): void {
    $tmp=backup_upload($_FILES['backup']??[]);
    $offset=filter_var($_POST['offset']??null,FILTER_VALIDATE_INT);
    $total=filter_var($_POST['total']??null,FILTER_VALIDATE_INT);
    $sha=$_POST['sha256']??'';
    $bytes=filesize($tmp);
    if($offset===false||$offset<0||!$total||$total>BACKUP_TRANSPORT||$offset>$total-$bytes||
        !is_string($sha)||($sha!==''&&!preg_match('/\A[a-f0-9]{64}\z/',$sha)))throw backup_invalid();
    if($offset===0){
        if(($_POST['id']??'')!=='')throw backup_invalid();
        $free=@disk_free_space(PRIVATE_DIR);
        if($free!==false&&$free<$total+16*BACKUP_MIB)throw backup_limit_error();
        $temp=backup_temp();
        try{$state=backup_stage($temp,'upload',['size'=>$total,'sha256'=>$sha]);}
        finally{if(is_file($temp))unlink($temp);}
    }else $state=backup_state('upload');
    $path=$state['path'];
    if(filesize($path)!==$offset||$total!==$state['size']||$sha!==$state['sha256'])throw backup_invalid();
    $in=fopen($tmp,'rb');$out=fopen($path,'ab');
    try{
        if(!$in||!$out||stream_copy_to_stream($in,$out)!==$bytes||!fflush($out))throw backup_failure();
    }finally{
        if($in)fclose($in);
        if($out)fclose($out);
    }
    $offset+=$bytes;
    if($offset===$total){
        $digest=hash_file('sha256',$path);
        if(!$digest||($sha!==''&&!hash_equals($sha,$digest))){backup_clear();throw backup_invalid();}
        $_SESSION['backup_transfer']['sha256']=$digest;
        $_SESSION['backup_transfer']['kind']='ready';
    }
    header('Content-Type: application/json');
    echo json_encode(['id'=>$state['id'],'offset'=>$offset],JSON_THROW_ON_ERROR);
}
function backup_saved(bool $download): void {
    $name=$_POST['saved']??null;
    $allowed=array_column(array_merge(backup_saved_list(true),auto_backup_list()),'name');
    if(!is_string($name)||!in_array($name,$allowed,true))throw backup_invalid();
    $path=backup_directory().'/'.$name;
    $size=filesize($path);
    if($download){backup_send($path,$name,0,$size);return;}
    if(!$size||$size>BACKUP_TRANSPORT)throw backup_invalid();
    // Pin an independent copy: rotation may run between preview and confirmation.
    $temp=backup_temp();
    try{
        if(!copy($path,$temp)||filesize($temp)!==$size)throw backup_failure();
        $info=backup_inspect($temp);
        backup_stage($temp,'checked',['info'=>$info,'size'=>$size,'encrypted'=>false,'sha256'=>hash_file('sha256',$temp)]);
    }finally{if(is_file($temp))unlink($temp);}
    header('Location: admin.php?view=backup#backup-transfer',true,303);
}
function backup_check_transfer(bool $restore): void {
    $state=backup_state($restore?'checked':'ready');
    $path=$state['path'];
    if(filesize($path)!==$state['size']||hash_file('sha256',$path)!==$state['sha256'])throw backup_invalid();
    $encrypted=file_get_contents($path,false,null,0,strlen(BACKUP_MAGIC))===BACKUP_MAGIC;
    $password=backup_password();
    if(!$encrypted&&$password!=='')throw backup_crypto_error();
    if($restore&&($_POST['confirm']??null)!=='1')throw backup_invalid();
    if($encrypted)$path=backup_crypt($path,$password,true);
    try{
        if(!$restore){
            $info=backup_inspect($path);
            $_SESSION['backup_transfer']=array_replace($state,['kind'=>'checked','info'=>$info,'encrypted'=>$encrypted]);
        }else{
            $actor=rows('SELECT id,username FROM admins WHERE id=:id',['id'=>(int)$_SESSION['admin_id']])[0]??null;
            backup_restore_path($path);
            if(function_exists('desk_log'))desk_log('restore_backup',null,null,'ok',$actor);
            backup_clear();
            $_SESSION=[];
            session_destroy();
        }
    }finally{if($encrypted)unlink($path);}
    header('Location: '.($restore?'admin.php':'admin.php?view=backup#backup-transfer'),true,303);
}
// Called only after admin.php's authentication and CSRF guard.
function backup_action(string $action): void {
    header('Cache-Control: no-store');
    switch($action){
        case 'backup_extra_create':backup_gc();backup_create();break;
        case 'backup_extra_part':backup_part();break;
        case 'backup_extra_saved_download':backup_saved(true);break;
        case 'backup_extra_saved_check':backup_saved(false);break;
        case 'backup_extra_chunk':backup_chunk();break;
        case 'backup_extra_check':backup_check_transfer(false);break;
        case 'backup_extra_restore':backup_check_transfer(true);break;
        case 'backup_extra_cancel':backup_clear();header('Location: admin.php?view=backup',true,303);break;
        default:throw backup_invalid();
    }
    exit;
}
