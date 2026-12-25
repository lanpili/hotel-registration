<?php
function registration_token_secret(): string {
    $path=PRIVATE_DIR.'/registration-form.key';
    $handle=@fopen($path,'c+');
    if(!$handle)throw new RuntimeException(t('保存失败，请稍后重试。'));
    if(!flock($handle,LOCK_EX)){fclose($handle);throw new RuntimeException(t('保存失败，请稍后重试。'));}
    try{
        rewind($handle);
        $secret=trim((string)stream_get_contents($handle));
        if(!preg_match('/\A[a-f0-9]{64}\z/',$secret)){
            $secret=bin2hex(random_bytes(32));
            if(!rewind($handle)||!ftruncate($handle,0)||fwrite($handle,$secret)!==64||!fflush($handle))throw new RuntimeException(t('保存失败，请稍后重试。'));
            @chmod($path,0600);
        }
        return $secret;
    }finally{
        flock($handle,LOCK_UN);
        fclose($handle);
    }
}

function registration_form_signature(string $reference,int $hotelId,int $issuedAt): string {
    $payload=APP_APPLICATION."\nregistration\n".$reference."\n".$hotelId."\n".$issuedAt;
    return hash_hmac('sha256',$payload,registration_token_secret());
}

function valid_registration_form_token(string $reference,int $hotelId,int $issuedAt,string $signature,?int $now=null): bool {
    if($hotelId<1||!preg_match('/\A[A-F0-9]{32}\z/',$reference)||!preg_match('/\A[a-f0-9]{64}\z/',$signature))return false;
    $now??=time();
    if($issuedAt<1||$issuedAt>$now+300||$issuedAt<$now-86400)return false;
    return hash_equals(registration_form_signature($reference,$hotelId,$issuedAt),$signature);
}
