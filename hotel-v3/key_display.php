<?php
declare(strict_types=1);
require_once __DIR__.'/integration.php';

function key_label(string $kind,int|string $id): string {
    if (!(($kind==='read' && (string)(int)$id===(string)$id && (int)$id>0)
        || ($kind==='bot' && (string)$id==='1')))
        throw new InvalidArgumentException('key_id');
    return $kind.'-'.$id;
}

function key_directory(bool $create=false): string {
    $parent=integration_secret_dir($create);
    $dir=$parent.'/key-display';
    if ($create && !is_dir($dir)) @mkdir($dir,0700);
    if ((@fileperms($parent)&0022) || is_link($dir) || !is_dir($dir) || (@fileperms($dir)&0077))
        throw new RuntimeException('key_directory');
    return $dir;
}

function key_bytes(string $path): string {
    if (is_link($path) || !is_file($path) || (@fileperms($path)&0077)) throw new RuntimeException('key_file');
    $bytes=@file_get_contents($path,false,null,0,4097);
    if (!$bytes || strlen($bytes)>4096) throw new RuntimeException('key_file');
    return $bytes;
}

// Publish complete files only. Concurrent first writers must never replace the master.
function key_write(string $path,#[SensitiveParameter] string $bytes,bool $master=false): void {
    $tmp=$path.'.'.bin2hex(random_bytes(16));
    $file=@fopen($tmp,'xb');
    if (!$file) throw new RuntimeException('key_write');
    try {
        if (!@chmod($tmp,0600) || @fwrite($file,$bytes)!==strlen($bytes) || !@fflush($file))
            throw new RuntimeException('key_write');
        if ($master ? (!@link($tmp,$path) && !is_file($path)) : !@rename($tmp,$path))
            throw new RuntimeException('key_write');
    } finally {
        fclose($file);
        @unlink($tmp);
    }
}

function key_save(string $kind,int|string $id,#[SensitiveParameter] string $plain): void {
    $label=key_label($kind,$id);
    if ($plain==='' || strlen($plain)>1024) throw new InvalidArgumentException('key_value');
    $dir=key_directory(true);
    $master=$dir.'/master';
    if (!file_exists($master)) key_write($master,sodium_crypto_aead_xchacha20poly1305_ietf_keygen(),true);
    $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $box=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain,$label,$nonce,key_bytes($master));
    key_write($dir.'/'.$label,$nonce.$box);
}

function key_forget(string $kind,int|string $id): void {
    $label=key_label($kind,$id);
    $dir=integration_secret_dir().'/key-display';
    if (!file_exists($dir)) return;
    $path=key_directory().'/'.$label;
    if (file_exists($path) && !@unlink($path)) throw new RuntimeException('key_delete');
}

function key_verified(string $kind,int|string $id): string {
    $label=key_label($kind,$id);
    $dir=key_directory();
    $data=key_bytes($dir.'/'.$label);
    $n=SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    $plain=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($data,$n),$label,substr($data,0,$n),key_bytes($dir.'/master'));
    if ($plain===false) throw new RuntimeException('key_invalid');
    if ($kind==='read') {
        $hash=rows('SELECT token_hash FROM integration_tokens WHERE id=:id AND revoked_at IS NULL',['id'=>(int)$id])[0]['token_hash']??'';
    } elseif ($kind==='bot') {
        require_once __DIR__.'/bot_key.php';
        $hash=bot_hash();
    }
    if (!hash_equals($hash,hash('sha256',$plain))) throw new RuntimeException('key_invalid');
    return $plain;
}

function key_available(string $kind,int|string $id): bool {
    try { key_verified($kind,$id); return true; }
    catch (Throwable) { return false; }
}