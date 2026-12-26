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

function registration_form_signature(string $reference,int $hotelId,int $issuedAt,?array $invitation=null,?string $directCode=null): string {
    $payload=APP_APPLICATION."\nregistration\n".$reference."\n".$hotelId."\n".$issuedAt;
    if($invitation!==null)$payload.="\ninvitation\n".$invitation['id']."\n".$invitation['revision'];
    if($directCode!==null)$payload.="\ndirect\n".$directCode;
    return hash_hmac('sha256',$payload,registration_token_secret());
}

function valid_registration_form_token(string $reference,int $hotelId,int $issuedAt,string $signature,?int $now=null,?array $invitation=null,?string $directCode=null): bool {
    if($hotelId<1||!preg_match('/\A[A-F0-9]{32}\z/',$reference)||!preg_match('/\A[a-f0-9]{64}\z/',$signature))return false;
    $now??=time();
    if($issuedAt<1||$issuedAt>$now+300||$issuedAt<$now-86400)return false;
    return hash_equals(registration_form_signature($reference,$hotelId,$issuedAt,$invitation,$directCode),$signature);
}
// Only normalized values that are actually persisted enter the fingerprint. Keep file
// order and guest ownership; never include PHP temporary paths or the UI language.
function registration_submission_hash(int $hotelId, string $arrival, string $departure, string $remarks, array $guests, array $uploads): string {
    $documents = [];
    foreach ($uploads as $index => $files) {
        foreach ($files as $file) {
            $digest = hash_file('sha256', $file['tmp']);
            if ($digest === false) throw new RuntimeException(t('上传失败，请重新选择文件。'));
            $documents[] = [$index, $file['name'], $file['mime'], $digest];
        }
    }
    return hash('sha256', json_encode([$hotelId, $arrival, $departure, $remarks, $guests, $documents], JSON_THROW_ON_ERROR));
}

function registration_by_key(string $key): ?array {
    return rows('SELECT reference, hotel_id, invitation_id, deleted_at, submission_hash FROM bookings WHERE request_key=:key OR (request_key IS NULL AND reference=:key)', ['key'=>$key])[0] ?? null;
}