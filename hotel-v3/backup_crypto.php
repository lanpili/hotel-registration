<?php
declare(strict_types=1);

// Version 1: magic | salt | sodium header | 1 MiB secretstream frames, final tag required.
// Fixed Argon2id13 parameters are part of the format; never take KDF costs from a file.
const BACKUP_MAGIC = "HOTELV3\x01";
function backup_sodium(): bool {
    return function_exists('sodium_crypto_pwhash')&&defined('SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13')&&
        function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull');
}
function backup_crypto_error(): RuntimeException {
    return new RuntimeException(backup_text('备份密码有误或文件损坏。','パスワードが違うかファイルが破損しています。','Wrong backup password or damaged file.'));
}
function backup_decrypt(string $path,string $password): string {
    if(!backup_sodium())throw new RuntimeException(backup_text('旧版 HBK 解密需要 PHP Sodium。','旧 HBK の復号には PHP Sodium が必要です。','Legacy HBK decryption requires PHP Sodium.'));
    $size=filesize($path);
    if(!$size||$size>BACKUP_TRANSPORT||$password===''||strlen($password)>1024)throw backup_crypto_error();
    $result=backup_temp();
    try{
        $in=fopen($path,'rb');$out=fopen($result,'wb');
        if(!$in||!$out)throw backup_failure();
        $saltBytes=SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $headerBytes=SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
        $overhead=SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        if($size<=strlen(BACKUP_MAGIC)+$saltBytes+$headerBytes+$overhead||fread($in,strlen(BACKUP_MAGIC))!==BACKUP_MAGIC)throw backup_crypto_error();
        $salt=fread($in,$saltBytes);
        $key=sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$password,$salt,2,64*BACKUP_MIB,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($in,$headerBytes),$key);
        $left=$size-ftell($in);
        while($left>0){
            $want=min($left,BACKUP_MIB+$overhead);
            $frame=fread($in,$want);
            if($frame===false||strlen($frame)!==$want)throw backup_crypto_error();
            $left-=$want;
            $tag=$left?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE:SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            $opened=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$frame,BACKUP_MAGIC);
            if(!$opened||$opened[1]!==$tag)throw backup_crypto_error();
            $data=$opened[0];
            if(fwrite($out,$data)!==strlen($data))throw backup_failure();
        }
        if(!fflush($out)||ftell($out)>BACKUP_TRANSPORT)throw backup_failure();
        $done=true;
        return $result;
    }finally{
        if(isset($key))sodium_memzero($key);
        if(isset($state))sodium_memzero($state);
        sodium_memzero($password);
        if(!empty($in))fclose($in);
        if(!empty($out))fclose($out);
        if(!isset($done))unlink($result);
    }
}