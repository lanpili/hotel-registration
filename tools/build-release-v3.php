<?php
// Builds isolated V3 deployment and OTA packages; never reads private runtime data.
if(PHP_SAPI!=='cli')exit(1);
if(!class_exists('ZipArchive'))throw new RuntimeException('The ZIP extension is required.');
$source=dirname(__DIR__).'/hotel-v3';
require $source.'/version.php';
require $source.'/updater.php';
require $source.'/update_feed.php';
// Ship only the audited reference files, never private consumer state.
$clientDir=__DIR__.'/relay-client';
$clientFiles=['README.md','relay_client.py','hostex_headcount.py'];
foreach($clientFiles as $file){
    if(is_link($clientDir.'/'.$file)||!is_file($clientDir.'/'.$file))throw new RuntimeException('Missing reference client file.');
}
$clientCode=file_get_contents($clientDir.'/relay_client.py');
if(preg_match_all('/^CLIENT_VERSION\s*=\s*\x27([^\x27]+)\x27\s*$/m',$clientCode,$matches)!==1 || $matches[1][0]!==APP_VERSION){
    throw new RuntimeException('Reference client version mismatch.');
}
$out=$argv[1]??(dirname(__DIR__).'/release/v3');
if(!is_dir($out)&&!mkdir($out,0700,true))throw new RuntimeException('Could not create release directory.');
$update=[];$deployment=[];
foreach(new DirectoryIterator($source) as $entry){
    if(!$entry->isFile()||$entry->isLink())continue;
    $name=$entry->getFilename();
    if(update_allowed_path($name)||in_array($name,['runtime_guard.php','recovery.php'],true)){
        $deployment[$name]=$entry->getPathname();
        if(update_allowed_path($name))$update[$name]=$entry->getPathname();
    }
}
foreach(new DirectoryIterator($source.'/assets') as $entry){
    if($entry->isFile()&&!$entry->isLink()&&preg_match('/\A[a-zA-Z0-9_-]+\.(?:js|css|svg|png|jpg|webp|ico)\z/',$entry->getFilename())){
        $path='assets/'.$entry->getFilename();$deployment[$path]=$entry->getPathname();$update[$path]=$entry->getPathname();
    }
}
foreach(new DirectoryIterator($source.'/api/v1') as $entry){
    if($entry->isFile()&&!$entry->isLink()&&in_array($entry->getFilename(),['registrations.php','.htaccess'],true)){
        $path='api/v1/'.$entry->getFilename();$deployment[$path]=$entry->getPathname();$update[$path]=$entry->getPathname();
    }
}
ksort($deployment);ksort($update);
$manifest=['application'=>APP_APPLICATION,'format'=>UPDATE_PACKAGE_FORMAT,'version'=>APP_VERSION,'min_php'=>APP_MIN_PHP,'built_at'=>date('c'),'files'=>[]];
foreach($update as $path=>$file)$manifest['files'][$path]=['size'=>filesize($file),'sha256'=>hash_file('sha256',$file)];
$raw=json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
$updatePath=$out.'/hotel-update-v3-'.APP_VERSION.'.zip';$zip=new ZipArchive();
if($zip->open($updatePath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not create update ZIP.');
$zip->addFromString('manifest.json',$raw);
foreach($update as $path=>$file)$zip->addFile($file,'payload/'.$path);
if(!$zip->close())throw new RuntimeException('Could not finish update ZIP.');
$deployPath=$out.'/hotel-v3-'.APP_VERSION.'.zip';$zip=new ZipArchive();
if($zip->open($deployPath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not create deployment ZIP.');
foreach($deployment as $path=>$file)$zip->addFile($file,'hotel-v3/'.$path);
foreach(['.htaccess','web.config'] as $name)$zip->addFile($source.'/private/'.$name,'hotel-v3/private/'.$name);
if(!$zip->close())throw new RuntimeException('Could not finish deployment ZIP.');
$clientPath=$out.'/relay-client-'.APP_VERSION.'.zip';
$clientZip=new ZipArchive();
if($clientZip->open($clientPath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not create client ZIP.');
foreach($clientFiles as $file){
    if(!$clientZip->addFile($clientDir.'/'.$file,'relay-client/'.$file))throw new RuntimeException('Missing client payload.');
}
if(!$clientZip->close())throw new RuntimeException('Could not finish client ZIP.');
echo 'Reference client: '.$clientPath.PHP_EOL;
$notesPath=__DIR__.'/release-notes-v3/'.APP_VERSION.'.json';
$notes=is_file($notesPath)?json_decode(file_get_contents($notesPath),true,16,JSON_THROW_ON_ERROR):['zh'=>'','ja'=>'','en'=>''];
$feed=['application'=>APP_APPLICATION,'format'=>2,'version'=>APP_VERSION,'min_php'=>APP_MIN_PHP,'size'=>filesize($updatePath),'sha256'=>hash_file('sha256',$updatePath),'notes'=>$notes];
$feedJson=json_encode($feed,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
parse_update_feed($feedJson);
$publish=$out.'/online-v3-'.APP_VERSION;
if(!is_dir($publish)&&!mkdir($publish,0700,true))throw new RuntimeException('Could not create online release directory.');
if(!copy($updatePath,$publish.'/'.basename($updatePath))||file_put_contents($publish.'/latest.json',$feedJson)!==strlen($feedJson))throw new RuntimeException('Could not prepare online release files.');
echo 'Version: '.APP_VERSION."\nDeployment: ".$deployPath."\nBackend update: ".$updatePath."\nPublish ZIP then latest.json from: ".$publish."\n";
