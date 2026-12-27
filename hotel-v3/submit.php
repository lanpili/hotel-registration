<?php
define('GUEST_ENTRY',basename(__FILE__));
require __DIR__ . '/app.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/guest_messages.php';
require_once __DIR__ . '/integration.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function party_result(?array $invitation): array {
    if(!$invitation)return [];
    $total=empty($invitation['party_mode'])?(int)$invitation['guest_count']:party_progress_total((int)$invitation['id'],(int)$invitation['guest_count']);
    $done=invitation_progress((int)$invitation['id']);
    return ['party'=>['done'=>$done,'total'=>$total,'left'=>max(0,$total-$done)]];
}
$saved=[]; $transaction=false; $failureCode='unexpected';
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST') { $failureCode='method_not_post';http_response_code(405);throw new RuntimeException(t('页面已失效，请刷新后重试。')); }
    $failureCode='request_too_large';check_upload_request();
    $failureCode='hotel_mismatch';
    $hotelSlug=input($_POST,'hotel',100);$hotel=rows('SELECT id,slug,active FROM hotels WHERE slug=:slug',['slug'=>$hotelSlug])[0]??null;
    if(!$hotel||$hotel['slug']!==current_hotel()['slug'])throw new RuntimeException(t('页面已失效，请刷新后重试。'));
    $failureCode='hotel_inactive';
    if((int)$hotel['active']!==1)throw new RuntimeException(t('此酒店当前已暂停登记，请联系酒店。'));
    $failureCode='form_token_invalid_or_expired';
    $requestKey=input($_POST,'reference',32);
    $issuedAtValue=input($_POST,'form_issued_at',12);
    $signature=input($_POST,'form_signature',64);
    if(!ctype_digit($issuedAtValue)||!valid_registration_form_token($requestKey,(int)$hotel['id'],(int)$issuedAtValue,$signature,null,$invitation))throw new RuntimeException(t('页面已失效，请刷新后重试。'));
    $invitationId=$invitation['id']??null;
    $existing=registration_by_key($requestKey);
    if(($_POST['action']??'')==='status'){
        $allowed=['hotel','lang','reference','form_signature','form_issued_at','action',$linkKey];
        if($_FILES || array_diff(array_keys($_POST),$allowed) ||
           ($existing && ($existing['invitation_id']!==$invitationId || $existing['hotel_id']!==(int)$hotel['id'] || $existing['deleted_at']!==null))){
            throw new RuntimeException(t('页面已失效，请刷新后重试。'));
        }
        $result=['ok'=>true,'received'=>$existing!==null];
        if($existing)$result['reference']=$existing['reference'];
        echo json_encode($result+party_result($invitation));exit;
    }
    if(!empty($invitation['party_mode'])&&!$isDemo){
        $failureCode='party_write';
        $response=party_write($invitation,$requestKey,$saved,$transaction);
        echo json_encode($response,JSON_INVALID_UTF8_SUBSTITUTE);exit;
    }
    if(isset($_POST['party_version'])||in_array($_POST['action']??null,['party_save','party_submit'],true))party_conflict();
    $failureCode='form_validation';
    [$arrival,$departure]=dates($_POST);
    $guestCount=guest_count($_POST);
    $remarks=input($_POST,'remarks',2000);
    $guests=$_POST['guests']??null;
    if($isDemo){
        if($remarks!==''||isset($_POST['documents']))throw new RuntimeException(sandbox_warning());
        for($i=0;$i<$guestCount;$i++){
            $person=sandbox_person($i);
            $posted=$guests[$i]??null;
            if(!is_array($posted)||count($posted)!==count($person))throw new RuntimeException(sandbox_warning());
            foreach($person as $key=>$value)if(($posted[$key]??null)!==$value)throw new RuntimeException(sandbox_warning());
        }
    }
    if (!is_array($guests)||count($guests)!==$guestCount) throw new RuntimeException(t('请填写所有必填项。'));
    $failureCode='guest_and_file_validation';
    $valid=[];$uploads=[];$fileCount=0;$totalSize=0;$limits=upload_limits();
    for($index=0;$index<$guestCount;$index++){
        if(!is_array($guests[$index]??null))throw new RuntimeException(t('请填写所有必填项。'));
        $failureCode='guest_field_validation';
        $valid[$index]=roster_guest($guests[$index],true,$index===0,$index+1);
        $failureCode='restored_or_uploaded_file_validation';
        $uploads[$index]=validated_uploads($index,false);
        if($valid[$index]['passport_mode']==='copy'&&!$uploads[$index])throw new RuntimeException(rt('请上传该住客自己的护照副本。'));
        if($valid[$index]['passport_mode']!=='copy'&&$uploads[$index])throw new RuntimeException(t('输入内容过长或格式错误。'));
        $fileCount+=count($uploads[$index]);$totalSize+=array_sum(array_column($uploads[$index],'size'));
    }
    $failureCode='upload_count_or_size_validation';
    $postedFiles=$_FILES['documents']['name']??[];
    if(!is_array($postedFiles)||array_diff_key($postedFiles,$valid))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    if($fileCount>$limits['count']||$totalSize>$limits['total'])throw new RuntimeException(t('上传总大小超过服务器限制，请减少文件后重试。'));
    if(input($_POST,'upload_count',3)!==(string)$fileCount)throw new RuntimeException(t('上传失败，请重新选择文件。'));
    $submissionHash=registration_submission_hash((int)$hotel['id'],$arrival,$departure,$remarks,$valid,$uploads);
    $failureCode='database_write';
    $db->exec('BEGIN IMMEDIATE');$transaction=true;
    // Validation and uploads may outlive a cancellation or reservation change.
    if($invitation){
        $fresh=invitation_resolve($invitation['token']);
        if(!$fresh || $fresh['id']!==$invitationId || $fresh['hotel_id']!==$hotel['id'] ||
           $fresh['revision']!==$invitation['revision']){
            http_response_code(410);
            throw new RuntimeException(t('页面已失效，请刷新后重试。'));
        }
    }
    // Another request can commit during validation or file hashing.
    $existing=registration_by_key($requestKey);
    if($existing){
        if($existing['invitation_id']!==$invitationId || $existing['hotel_id']!==(int)$hotel['id'] || $existing['deleted_at']!==null ||
           !hash_equals((string)$existing['submission_hash'],$submissionHash)){
            throw new RuntimeException(guest_messages()['conflict']);
        }
        $db->exec('ROLLBACK');$transaction=false;
        echo json_encode(['ok'=>true,'reference'=>$existing['reference']]+party_result($invitation));exit;
    }
    // Check capacity only for new submissions, under the same lock as INSERT.
    if($invitation){
        $failureCode='invitation_capacity';
        if(invitation_occupied($invitationId)+$guestCount>(int)$fresh['guest_count']){
            http_response_code(409);
            throw new RuntimeException(t('页面已失效，请刷新后重试。'));
        }
        $failureCode='database_write';
    }
    $submittedAt=new DateTimeImmutable('now');
    $reference=($isDemo?'DEMO-':'').next_booking_reference($submittedAt->format('Ymd'));
    query('INSERT INTO bookings(reference,arrival,departure,remarks,created_at,guest_count,request_key,hotel_id,submission_hash,invitation_id,room) VALUES(:reference,:arrival,:departure,:remarks,:created,:count,:key,:hotel,:hash,:invitation,:room)', ['room'=>$isDemo?'':setting('default_room_'.$hotel['id']),'invitation'=>$invitationId,'hash'=>$submissionHash,'reference'=>$reference,'arrival'=>$arrival,'departure'=>$departure,'remarks'=>$remarks,'created'=>$submittedAt->format('c'),'count'=>$guestCount,'key'=>$requestKey,'hotel'=>(int)$hotel['id']]);
    $bookingId=$db->lastInsertRowID();
    foreach($valid as $index=>$guest)store_uploads($uploads[$index],save_roster_guest($bookingId,$guest),$saved,(int)$hotel['id']);
    if(!$isDemo)integration_emit('registration.created',(int)$bookingId);
    $party=party_result($invitation);
    $db->exec('COMMIT');$transaction=false;
}catch(Throwable $error){
    if($transaction)$db->exec('ROLLBACK');
    foreach($saved as $path)if(is_file($path))unlink($path);
    // A replay missing a previously uploaded file is not a successful retry either.
    if(isset($existing) && $error instanceof RuntimeException){
        http_response_code(409);
        echo json_encode(['ok'=>false,'code'=>'submission_conflict','error'=>guest_messages()['conflict']]);exit;
    }
    if(http_response_code()<400)http_response_code($error instanceof RuntimeException?422:500);
    $message=$error instanceof RuntimeException?$error->getMessage():t('保存失败，请稍后重试。');
    error_log('Hotel registration failure ['.$failureCode.']; exception='.get_class($error));
    echo json_encode(['ok'=>false,'error'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

echo json_encode(['ok'=>true,'reference'=>$reference]+$party);