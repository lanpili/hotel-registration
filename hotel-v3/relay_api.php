<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
function relay_reply(int $status,array $body=['ok'=>false]): never {
    http_response_code($status);
    echo json_encode($body,JSON_THROW_ON_ERROR);
    exit;
}
set_exception_handler(static fn(Throwable $e)=>relay_reply(503));
if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) relay_reply(403);
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) relay_reply(405);
$authorization=(($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '' ? $_SERVER['HTTP_AUTHORIZATION'] : ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if (!preg_match('/^Bearer ([a-f0-9]{64})$/iD',$authorization,$matches)) relay_reply(401);
require_once __DIR__.'/runtime_guard.php';
require_once __DIR__.'/relay.php';
$q=relay_db();
$hash=hash('sha256',$matches[1]);
$authorized=static function()use($q,$hash,$matches):bool {
    $state=$q->querySingle('SELECT token FROM state WHERE marker IS NOT NULL',true);
    if(!$state)return false;
    if(hash_equals((string)$state['token'],$hash))return true;
    if(!is_file(__DIR__.'/bot_key.php'))return false;
    require_once __DIR__.'/bot_key.php';
    return bot_allowed($matches[1],'relay');
};
if (!$q || !$authorized()) relay_reply(401);
if ($method==='POST') {
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') relay_reply(415);
    $raw=file_get_contents('php://input',false,null,0,4097);
    if (strlen($raw)>4096) relay_reply(413);
    $ids=json_decode($raw,false,4)->ack??null;
    if (!is_array($ids) || !$ids || count($ids)>100) relay_reply(400);
    foreach ($ids as $id) if (!is_int($id) || $id<=0) relay_reply(400);
}
// Serialize with revocation and restrict acknowledgements to the delivered prefix.
$q->exec('BEGIN IMMEDIATE');
if (!$authorized()) {
    $q->exec('ROLLBACK');
    relay_reply(401);
}
relay_cleanup();
if ($method==='GET') {
    $rows=$q->query('SELECT id,payload FROM events WHERE payload IS NOT NULL ORDER BY id LIMIT 100');
    $events=[];
    $last=0;
    while ($row=$rows->fetchArray(SQLITE3_ASSOC)) {
        $last=$row['id'];
        $events[]=['id'=>$last]+json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR);
    }
    $q->exec("UPDATE state SET delivered=max(delivered,$last),last_read=".time());
    $body=compact('events');
} else {
    $q->exec('UPDATE events SET payload=NULL WHERE payload IS NOT NULL AND id<=(SELECT delivered FROM state) AND id IN ('.implode(',',$ids).')');
    $body=['acked'=>$q->changes()];
}
$q->exec('COMMIT');
relay_reply(200,$body);
