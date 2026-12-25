<?php
// Standalone rescue entry: no application files or database are loaded.
session_name('hotel_update_recovery');
session_set_cookie_params(['httponly'=>true,'samesite'=>'Strict','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off']);
session_start();
if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
$root=__DIR__.'/private/updates';$message='';$success=false;
function rescue_escape($value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function rescue_allowed(string $path): bool {
    return !in_array($path,['runtime_guard.php','recovery.php','diagnostics.php'],true)&&preg_match('~\A(?:[a-z][a-z0-9_-]*\.php|api/v1/registrations\.php|api/v1/\.htaccess|README\.md|assets/[a-zA-Z0-9_-]+\.(?:js|css|svg|png|jpg|webp|ico))\z~',$path)===1;
}
$backups=[];
if(is_dir($root.'/backups'))foreach(scandir($root.'/backups') as $id)if(preg_match('/\Apre-update-\d{8}-\d{6}-[a-f0-9]{8}\z/',$id)&&is_file($root.'/backups/'.$id.'/journal.json'))$backups[]=$id;
rsort($backups);
if($_SERVER['REQUEST_METHOD']==='POST'){
    $lock=null;
    try{
        if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf']))throw new RuntimeException('请刷新页面后重试。');
        if(($_SESSION['blocked_until']??0)>time())throw new RuntimeException('尝试过于频繁，请稍后重试。');
        $expected=is_file($root.'/recovery-key.txt')?trim(file_get_contents($root.'/recovery-key.txt')):'';
        if($expected===''||!is_string($_POST['key']??null)||!hash_equals($expected,trim($_POST['key']))){$_SESSION['blocked_until']=time()+5;throw new RuntimeException('恢复密钥不正确。');}
        $id=$_POST['backup']??'';
        if(!is_string($id)||!in_array($id,$backups,true))throw new RuntimeException('请选择程序备份。');
        $backup=$root.'/backups/'.$id;$journal=json_decode(file_get_contents($backup.'/journal.json'),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($journal['files']??null))throw new RuntimeException('程序备份无效。');
        foreach($journal['files'] as $path=>$info){
            if(!rescue_allowed($path)||is_link(__DIR__.'/'.$path)||is_link(dirname(__DIR__.'/'.$path)))throw new RuntimeException('程序备份无效。');
            if($info['existed']&&(!is_file($backup.'/'.$path)||!hash_equals($info['sha256'],hash_file('sha256',$backup.'/'.$path))))throw new RuntimeException('程序备份不完整。');
        }
        $lock=fopen(__DIR__.'/private/update.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('系统正在处理请求，请稍后重试。');
        if(file_put_contents(__DIR__.'/private/update-maintenance.json',json_encode(['backup'=>$id]))===false)throw new RuntimeException('无法进入恢复状态。');
        foreach($journal['files'] as $path=>$info){
            $target=__DIR__.'/'.$path;
            if($info['existed']){
                $temp=tempnam($root,'rescue-');
                if(!copy($backup.'/'.$path,$temp)){unlink($temp);throw new RuntimeException('恢复失败，请检查文件权限后重试。');}
                chmod($temp,$info['mode']);
                if(!rename($temp,$target)){unlink($temp);throw new RuntimeException('恢复失败，请检查文件权限后重试。');}
            }elseif(is_file($target)&&!unlink($target))throw new RuntimeException('恢复失败，请检查文件权限后重试。');
            if(function_exists('opcache_invalidate'))opcache_invalidate($target,true);
        }
        if(is_file(__DIR__.'/private/update-maintenance.json'))unlink(__DIR__.'/private/update-maintenance.json');
        $success=true;$message='程序已恢复。数据库、照片和酒店设置未被替换。';
    }catch(Throwable $error){$message=$error->getMessage();}
    finally{if($lock){flock($lock,LOCK_UN);fclose($lock);}}
}
header('Cache-Control: no-store');
?>
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>系统恢复 / System recovery</title><style>body{font:16px sans-serif;background:#f3f6f3;color:#21332f;margin:0;padding:30px}main{max-width:560px;margin:40px auto;background:white;padding:26px;border:1px solid #dae2dc;border-radius:12px}label{display:block;margin:18px 0}input,select,button{box-sizing:border-box;width:100%;font:inherit;padding:12px;margin-top:8px}button{background:#276450;color:white;border:0;border-radius:6px;cursor:pointer}p{line-height:1.7}a{color:#276450}</style></head><body><main><h1>系统恢复</h1><p>使用更新前保存的恢复密钥，恢复旧程序。此入口独立于后台，后台打不开时也能使用。</p><?php if($message): ?><p role="status"><?= rescue_escape($message) ?></p><?php endif; ?><?php if(!$success): ?><form method="post"><input type="hidden" name="csrf" value="<?= rescue_escape($_SESSION['csrf']) ?>"><label>恢复密钥<input type="password" name="key" required autocomplete="off"></label><label>程序备份<select name="backup" required><?php foreach($backups as $id): ?><option value="<?= rescue_escape($id) ?>"><?= rescue_escape($id) ?></option><?php endforeach; ?></select></label><button>恢复程序</button></form><?php endif; ?><p><a href="admin.php">返回后台</a></p></main></body></html>
