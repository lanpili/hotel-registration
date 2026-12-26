<?php
declare(strict_types=1);
define('REG_API',true);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$transaction=false;
try {
    if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) throw new DomainException('forbidden',403);
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) {
        header('Allow: GET, POST');
        throw new DomainException('method',405);
    }
    $auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if ($auth==='') throw new DomainException('unauthorized',401);
    if ($method==='POST') {
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
            throw new DomainException('content_type',415);
        $body=file_get_contents('php://input',false,null,0,8193);
        if ($body===false || strlen($body)>8192) throw new DomainException('invalid',422);
        $input=json_decode($body,true,8);
        // Permit round-tripping the snapshot, but never accept a replacement guest count.
        $accepted=['action','hotel_id','stay_code','invitation_id','revision','registered','guest_agreed','reason',
            'ok','expected','confirmed','remaining'];
        if (!is_array($input) || array_diff(array_keys($input),$accepted)) throw new DomainException('invalid',422);
    } else {
        $input=$_GET;
        $input['hotel_id']=filter_var($input['hotel_id']??null,FILTER_VALIDATE_INT);
    }
    $hotel=$input['hotel_id']??null;
    $stay=$input['stay_code']??null;
    if (!is_int($hotel) || $hotel<1 || !is_string($stay) || !preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D',$stay))
        throw new DomainException('invalid',422);
    require_once __DIR__.'/app.php';
    require_once __DIR__.'/integration.php';
    require_once __DIR__.'/attendance.php';
    $db->exec($method==='POST'?'BEGIN IMMEDIATE':'BEGIN');
    $transaction=true;
    $actor=attendance_authorize($auth,$hotel);
    $result=$method==='GET'?attendance_snapshot($hotel,$stay):attendance_change($input,$actor);
    unset($result['binding']);
    $db->exec('COMMIT');
    $transaction=false;
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if ($transaction) $db->exec('ROLLBACK');
    http_response_code($e instanceof DomainException?$e->getCode():503);
    echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'unavailable']);
}
