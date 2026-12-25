<?php
const UPDATE_FEED_URL = 'https://raw.githubusercontent.com/lanpili/hotel-registration/updates/';
const UPDATE_FEED_LIMIT = 16384;

function update_feed_fetch(string $filename,int $limit): string {
    if($filename!=='latest.json'&&!preg_match('/\Ahotel-update-v3-[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}\.zip\z/',$filename))throw invalid_update();
    if(!function_exists('curl_init'))throw new RuntimeException(t('在线检查需要 PHP cURL，仍可手动上传 ZIP。'));
    $url=UPDATE_FEED_URL.$filename;
    if($filename==='latest.json')$url.='?check='.bin2hex(random_bytes(8));
    $handle=curl_init($url);
    $body='';
    try{
        curl_setopt_array($handle,[
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>15,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Cache-Control: no-cache','Accept-Encoding: identity'],
            CURLOPT_USERAGENT=>'HotelRegistration/'.APP_VERSION,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body,$limit): int {
                if(strlen($body)+strlen($chunk)>$limit)return 0;
                $body.=$chunk;return strlen($chunk);
            },
        ]);
        if(curl_exec($handle)!==true||curl_getinfo($handle,CURLINFO_RESPONSE_CODE)!==200||$body===''){
            error_log('Hotel update feed: '.$filename.' HTTP '.curl_getinfo($handle,CURLINFO_RESPONSE_CODE).' cURL '.curl_errno($handle));
            throw new RuntimeException(t('无法读取更新服务器，请检查发布文件或使用手动上传。'));
        }
        return $body;
    }finally{curl_close($handle);}
}
function parse_update_feed(string $raw): array {
    $item=json_decode($raw,true,16);
    if(!is_array($item)||($item['application']??null)!==APP_APPLICATION||($item['format']??null)!==2
       ||!is_string($item['version']??null)||!preg_match('/\A[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}\z/',$item['version'])
       ||!is_string($item['min_php']??null)||!preg_match('/\A[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}\z/',$item['min_php'])
       ||!is_int($item['size']??null)||$item['size']<1||$item['size']>UPDATE_MAX_ZIP
       ||!is_string($item['sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$item['sha256'])
       ||!is_array($item['notes']??null))throw new RuntimeException(t('在线版本清单格式无效。'));
    $notes=[];
    foreach(['zh','ja','en'] as $code){
        $note=$item['notes'][$code]??'';
        if(!is_string($note)||strlen($note)>2000)throw new RuntimeException(t('在线版本清单格式无效。'));
        $notes[$code]=$note;
    }
    return array_intersect_key($item,array_flip(['version','min_php','size','sha256']))+['notes'=>$notes,'checked_at'=>time()];
}
function check_online_update(): void {
    unset($_SESSION['update_feed']);
    $_SESSION['update_feed']=parse_update_feed(update_feed_fetch('latest.json',UPDATE_FEED_LIMIT));
}
function online_update_status(): ?array {
    $stored=$_SESSION['update_feed']??null;
    return is_array($stored)&&$stored['checked_at']>=time()-600?$stored:null;
}
function stage_online_update(): array {
    unset($_SESSION['update_stage']);
    $release=online_update_status();
    if(!$release||version_compare($release['version'],APP_VERSION,'<='))throw new RuntimeException(t('请先重新检查更新。'));
    if(version_compare(PHP_VERSION,$release['min_php'],'<'))throw new RuntimeException(t('服务器PHP版本不满足更新要求。').' (PHP '.PHP_VERSION.' < '.$release['min_php'].')');
    if(!class_exists('ZipArchive'))throw new RuntimeException(t('更新需要ZIP组件。'));
    $body=update_feed_fetch('hotel-update-v3-'.$release['version'].'.zip',$release['size']);
    if(strlen($body)!==$release['size']||!hash_equals($release['sha256'],hash('sha256',$body)))throw invalid_update();
    $temp=tempnam(update_directory().'/staging','online-');
    if($temp===false)throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
    try{
        if(file_put_contents($temp,$body)!==$release['size'])throw new RuntimeException(t('更新目录不可写，请检查服务器权限。'));
        unset($body);
        return stage_update_zip($temp,$release);
    }finally{unlink($temp);}
}
