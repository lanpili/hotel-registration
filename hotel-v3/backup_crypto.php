<?php
declare(strict_types=1);

// Version 1: magic | salt | sodium header | 1 MiB secretstream frames, final tag required.
// Fixed Argon2id13 parameters are part of the format; never take KDF costs from a file.
const BACKUP_MAGIC = "HOTELV3\x01";
function backup_sodium(): bool {
    return function_exists('sodium_crypto_pwhash')&&defined('SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13')&&
        function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')&&
        function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull');
}
function backup_crypto_error(): RuntimeException {
    return new RuntimeException(backup_text('备份密码有误或文件损坏。','パスワードが違うかファイルが破損しています。','Wrong backup password or damaged file.'));
}
function backup_crypt(string $path,string $password,bool $decrypt): string {
    if(!backup_sodium())throw new RuntimeException(backup_text('加密功能需要 PHP Sodium。','暗号化には PHP Sodium が必要です。','Encryption requires PHP Sodium.'));
    $size=filesize($path);
    if(!$size||$size>BACKUP_TRANSPORT||$password===''||strlen($password)>1024)throw backup_crypto_error();
    $result=backup_temp();
    try{
        $in=fopen($path,'rb');$out=fopen($result,'wb');
        if(!$in||!$out)throw backup_failure();
        $saltBytes=SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $headerBytes=SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
        $overhead=SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        if($decrypt){
            if($size<=strlen(BACKUP_MAGIC)+$saltBytes+$headerBytes+$overhead||fread($in,strlen(BACKUP_MAGIC))!==BACKUP_MAGIC)throw backup_crypto_error();
            $salt=fread($in,$saltBytes);
        }else $salt=random_bytes($saltBytes);
        $key=sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$password,$salt,2,64*BACKUP_MIB,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        if($decrypt){
            $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($in,$headerBytes),$key);
        }else{
            [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $prefix=BACKUP_MAGIC.$salt.$header;
            if(fwrite($out,$prefix)!==strlen($prefix))throw backup_failure();
        }
        $left=$size-ftell($in);
        while($left>0){
            $want=min($left,BACKUP_MIB+($decrypt?$overhead:0));
            $frame=fread($in,$want);
            if($frame===false||strlen($frame)!==$want)throw backup_crypto_error();
            $left-=$want;
            $tag=$left?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE:SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            if($decrypt){
                $opened=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$frame,BACKUP_MAGIC);
                if(!$opened||$opened[1]!==$tag)throw backup_crypto_error();
                $data=$opened[0];
            }else $data=sodium_crypto_secretstream_xchacha20poly1305_push($state,$frame,BACKUP_MAGIC,$tag);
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
