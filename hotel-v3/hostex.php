<?php
declare(strict_types=1);

// Public link origin is set explicitly by the administrator, never from HTTP_HOST.
// This URL is sent to Hostex, not used as an API destination.
function hx_base_url(string $input): string {
    if (!str_starts_with($input,'https://')) throw new RuntimeException('hostex_url');
    [, $port, $url]=integration_endpoint($input);
    if ($port!==443 || str_contains(substr($url,8),'//')) throw new RuntimeException('hostex_url');
    integration_target($url);
    return rtrim($url,'/').'/';
}

function hx_dir(bool $create): ?string {
    try { $dir=integration_secret_dir($create).'/hostex'; }
    catch (RuntimeException $e) {
        if (!$create) return null;
        throw $e;
    }
    if (is_link($dir)) throw new RuntimeException('hostex_storage');
    if (!is_dir($dir)) {
        if (!$create) return null;
        if (!@mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException('hostex_storage');
    }
    if (DIRECTORY_SEPARATOR==='/' && (@fileperms($dir)&0077)) throw new RuntimeException('hostex_storage');
    return $dir;
}

function hx_write(string $dir,string $name,string $bytes): void {
    $tmp=@tempnam($dir,'hx');
    if (!$tmp) throw new RuntimeException('hostex_storage');
    try {
        if (dirname($tmp)!==$dir || !@chmod($tmp,0600) || @file_put_contents($tmp,$bytes)!==strlen($bytes)
            || !@rename($tmp,$dir.'/'.$name)) throw new RuntimeException('hostex_storage');
    } finally { if (is_file($tmp)) @unlink($tmp); }
}

function hx_key(string $dir,bool $create): string {
    $path=$dir.'/config.key';
    if (is_link($path)) throw new RuntimeException('hostex_key');
    if ($create && !file_exists($path) && !file_exists($dir.'/config.enc')) hx_write($dir,'config.key',random_bytes(32));
    $key=@file_get_contents($path);
    if ($key===false || strlen($key)!==32) throw new RuntimeException('hostex_key');
    return $key;
}

function hx_config(): array {
    $dir=hx_dir(false);
    if (!$dir || !file_exists($dir.'/config.enc')) return ['enabled'=>false,'direct'=>false,'token'=>'','secret'=>'','base_url'=>'','mapping'=>[],'properties'=>[],'webhook_id'=>0,'progress'=>false,'tags'=>false];
    $raw=@file_get_contents($dir.'/config.enc');
    if ($raw===false || strlen($raw)<29) throw new RuntimeException('hostex_config');
    $json=openssl_decrypt(substr($raw,28),'aes-256-gcm',hx_key($dir,false),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
    if ($json===false) throw new RuntimeException('hostex_config');
    $config=json_decode($json,true,32,JSON_THROW_ON_ERROR)+['direct'=>false];
    // Retired configurations stay inert until an explicit local disable.
    if ($config['direct']) $config['enabled']=false;
    $config['progress']=$config['enabled']===true && ($config['progress']??false)===true;
    $config['tags']=$config['progress'] && ($config['tags']??false)===true;
    return $config;
}

// Serialize all administration updates (including remote setup) under one lock.
function hx_store(array $config): void {
    $dir=hx_dir(true);
    $iv=random_bytes(12);
    $cipher=openssl_encrypt(json_encode($config,JSON_THROW_ON_ERROR),'aes-256-gcm',hx_key($dir,true),OPENSSL_RAW_DATA,$iv,$tag);
    if ($cipher===false) throw new RuntimeException('hostex_config');
    hx_write($dir,'config.enc',$iv.$tag.$cipher);
}
function hx_api(string $method,string $path,array $params=[]): array {
    $c=hx_config();
    if ($c['direct'] && $method!=='GET') throw new RuntimeException('hostex_read_only');
    if (str_ends_with($path,'/tags') && !$c['tags']) throw new RuntimeException('hostex_disabled');
    return hx_request($c['token'],$method,$path,$params);
}

function hx_request(string $token,string $method,string $path,array $params=[]): array {
    // Stay codes are rawurlencoded by the worker; only ':' needs escaping.
    $stay='~\Areservations/(?:[a-zA-Z0-9_-]|%3A)(?:[a-zA-Z0-9_.-]|%3A){0,127}/';
    $field=preg_match($stay.'custom_fields\z~',$path);
    $tag=preg_match($stay.'tags\z~',$path) && array_keys($params)===['tag_name']
        && in_array($params['tag_name'],['未登记','部分登记','人数待核对','登记完成'],true);
    $allowed=match ($method) {
        'GET'=>$field || in_array($path,['properties','reservations','webhooks'],true),
        'POST'=>$tag || $path==='webhooks',
        'DELETE'=>$tag || preg_match('~\Awebhooks/[1-9][0-9]*\z~',$path),
        'PATCH'=>$field || (preg_match('~\Awebhooks/[1-9][0-9]*\z~',$path)
            && array_keys($params)===['events'] && is_array($params['events']) && array_is_list($params['events'])
            && !array_diff(['reservation_created','reservation_updated','reservation_cancelled'],$params['events'])),
        default=>false,
    };
    if (!$allowed || !preg_match('/\A[!-~]{1,4096}\z/',$token)) throw new RuntimeException('hostex_request');
    $url='https://api.hostex.io/v3/'.$path;
    if ($method==='GET' && $params) $url.='?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
    $options=[CURLOPT_URL=>$url,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Hostex-Access-Token: '.$token,'Accept: application/json','Content-Type: application/json']];
    if ($tag || $method==='POST' || $method==='PATCH') $options[CURLOPT_POSTFIELDS]=json_encode($params,JSON_THROW_ON_ERROR);
    $ch=curl_init();
    if (!$ch || !curl_setopt_array($ch,$options)) throw new RuntimeException('hostex_transport');
    $body=curl_exec($ch);
    $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if (!is_string($body) || $status!==200) throw new RuntimeException('hostex_http_'.$status);
    $result=json_decode($body,true,64,JSON_BIGINT_AS_STRING);
    $code=$result['error_code']??null;
    if (is_int($code) && $code!==200) throw new RuntimeException('hostex_http_'.$code);
    if ($code!==200 || !is_array($result['data']??[])) throw new RuntimeException('hostex_response');
    return $result['data']??[];
}

function hx_properties(string $token,bool $probe=false): array {
    $out=[];
    $limit=$probe?1:100;
    for ($offset=0;$offset<10000;$offset+=$limit) {
        $data=hx_request($token,'GET','properties',compact('offset','limit'));
        $page=$data['properties']??null;
        if (!is_array($page)) throw new RuntimeException('hostex_properties');
        foreach ($page as $property) {
            $id=$property['id']??null;
            if (!is_int($id) || $id<1 || isset($out[$id])) throw new RuntimeException('hostex_property');
            $out[$id]=(string)($property['title']??'');
        }
        if ($probe || count($page)<$limit || count($out)>=($data['total']??PHP_INT_MAX)) return $out;
    }
    throw new RuntimeException('hostex_property_limit');
}
