<?php
declare(strict_types=1);
ini_set('display_errors','0');

function reveal_reply(int $status,#[SensitiveParameter] ?string $token=null): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    exit(json_encode($token===null ? ['ok'=>false] : ['ok'=>true,'token'=>$token]));
}

if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) reveal_reply(403);
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
    header('Allow: POST');
    reveal_reply(405);
}
try {
    require __DIR__.'/app.php';
    require_once __DIR__.'/key_display.php';
    if (!admin()) reveal_reply(403);
    csrf();
    $kind=$_POST['kind']??null;
    $id=$_POST['id']??null;
    if (!is_string($kind) || !is_string($id)) reveal_reply(400);
    try { key_label($kind,$id); } catch (InvalidArgumentException) { reveal_reply(400); }

    // Reserve an attempt atomically across sessions before doing expensive verification.
    $address='key-reveal:'.(int)$_SESSION['admin_id'];
    $now=time();
    query('INSERT INTO login_throttle(address,failures,blocked_until) VALUES(:address,1,0)
        ON CONFLICT(address) DO UPDATE SET failures=(failures+1)%5,
        blocked_until=CASE WHEN failures>=4 THEN :now+60 ELSE 0 END
        WHERE blocked_until<=:now',compact('address','now'));
    if ($db->changes()!==1) reveal_reply(429);
    $password=$_POST['password']??null;
    // admin() checked the session stamp against the current database hash.
    if (!is_string($password) || $password==='' || strlen($password)>1000
        || !password_verify($password,$_SESSION['auth_stamp']) || !admin()) reveal_reply(403);
    query('DELETE FROM login_throttle WHERE address=:address',compact('address'));
    try { $token=key_verified($kind,$id); } catch (Throwable) { reveal_reply(404); }
    reveal_reply(200,$token);
} catch (Throwable) { reveal_reply(403); }
