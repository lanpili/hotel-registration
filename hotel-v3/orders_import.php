<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc<2 || $argc>3 || !preg_match('/^[1-9][0-9]*$/D',$argv[1]) || (string)(int)$argv[1]!==$argv[1]){
    fwrite(STDERR,"Usage: php orders_import.php HOTEL_ID [snapshot.json|-]\n");exit(2);
}
// app.php may exit with a maintenance message and an otherwise successful status.
$booted=false;
register_shutdown_function(static function()use(&$booted){if(!$booted)exit(1);});
try{
    define('REG_API',true);
    require __DIR__.'/app.php';
    require __DIR__.'/orders.php';
    $booted=true;
    $path=$argv[2]??'-';
    if($path==='-')$text=stream_get_contents(STDIN,ORDERS_BYTES+1);
    elseif(stream_is_local($path) && is_file($path))$text=@file_get_contents($path,false,null,0,ORDERS_BYTES+1);
    else throw new RuntimeException();
    $count=orders_sync((int)$argv[1],orders_json($text));
    fwrite(STDOUT,"Imported $count orders.\n");
}catch(Throwable $error){
    fwrite(STDERR,"Order snapshot rejected.\n");exit(1);
}
