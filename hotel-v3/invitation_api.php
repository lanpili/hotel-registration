<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Asia/Tokyo');

function invitation_fail(int $status, string $code): never {
    global $db, $rateRecorded;
    if ($rateRecorded ?? false) {
        // Keep the authenticated hit, never a partial invitation change.
        $rateRecorded = false;
        $db->exec('ROLLBACK TO invitation_work; COMMIT');
    }
    http_response_code($status);
    echo json_encode(['success'=>false, 'error'=>['code'=>$code, 'request_id'=>bin2hex(random_bytes(12))]]);
    exit;
}
set_exception_handler(fn(Throwable $e) => invitation_fail(500, 'internal_error'));
set_error_handler(static function () { throw new RuntimeException('runtime'); });
require_once __DIR__.'/invitations.php';

function invitation_url(string $token): string {
    // Origin-relative: never trust Host, Forwarded, or a scheme-relative path.
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (!preg_match('~^/(?:[A-Za-z0-9_.%+-]+/)*invitation_api\.php$~D', $script)) {
        invitation_fail(500, 'invalid_install_path');
    }
    return rtrim(dirname($script), '/').'/?r='.$token;
}

function invitation_date(mixed $value): string {
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $parts)
        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        invitation_fail(400, 'invalid_date');
    }
    return $value;
}

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET','POST'], true)) invitation_fail(405, 'method_not_allowed');
if (!in_array($_SERVER['HTTPS'] ?? '', ['on','1'], true)) invitation_fail(403, 'https_required');
if (!preg_match('/^Bearer ([A-Za-z0-9_-]{40,120})$/D',
    (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '' ? $_SERVER['HTTP_AUTHORIZATION'] : ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')), $match)) {
    invitation_fail(401, 'unauthorized');
}
$write = $method === 'POST';
$input = $_GET;
if ($write) {
    if ($_GET || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        invitation_fail(400, 'json_required');
    }
    $body = file_get_contents('php://input', false, null, 0, 4097);
    if (strlen($body) > 4096) invitation_fail(413, 'payload_too_large');
    $input = json_decode($body, true, 8);
    if (!is_array($input)) invitation_fail(400, 'invalid_json');
}

$lock = fopen(__DIR__.'/private/update.lock', 'c');
if (!flock($lock, LOCK_SH|LOCK_NB) || is_file(__DIR__.'/private/update-maintenance.json')) {
    invitation_fail(503, 'maintenance');
}
$db = new SQLite3(__DIR__.'/private/hotel.sqlite', SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->busyTimeout(5000);
$db->exec('PRAGMA foreign_keys=ON; BEGIN IMMEDIATE');
if ($db->querySingle("SELECT value FROM settings WHERE key='integration_api'") !== '1') {
    invitation_fail(403, 'api_disabled');
}
$auth = invitation_query('SELECT id,hotel_ids FROM integration_tokens WHERE token_hash=:hash AND revoked_at IS NULL',
    ['hash'=>hash('sha256', $match[1])])->fetchArray(SQLITE3_ASSOC);
if (!$auth) invitation_fail(401, 'unauthorized');
$bucket = $auth['id'];
$now = time();
invitation_query('INSERT INTO integration_rate VALUES(:bucket,1,:next) ON CONFLICT(bucket) DO UPDATE SET
    hits=CASE WHEN expires_at<=:now THEN 1 ELSE hits+1 END,
    expires_at=CASE WHEN expires_at<=:now THEN :next ELSE expires_at END',
    ['bucket'=>$bucket, 'now'=>$now, 'next'=>$now+60]);
$db->exec('SAVEPOINT invitation_work');
$rateRecorded = true;
$hits = invitation_query('SELECT hits FROM integration_rate WHERE bucket=:bucket', compact('bucket'))->fetchArray()[0];
if ($hits > 120) invitation_fail(429, 'rate_limited');
if ($write) {
    $secret = (string)getenv('ARASHI_INVITATION_KEY');
    if (strlen($secret) < 32 || hash_equals($secret, $match[1]) ||
        !hash_equals($secret, $_SERVER['HTTP_X_INVITATION_KEY'] ?? '')) {
        invitation_fail(403, 'write_forbidden');
    }
}

$hotel = $input['hotel_id'] ?? null;
if (!$write && is_string($hotel) && preg_match('/^[1-9]\d{0,14}$/D', $hotel)) $hotel = (int)$hotel;
if (!is_int($hotel) || $hotel < 1) invitation_fail(400, 'invalid_hotel');
if (!in_array($hotel, array_map('intval', json_decode($auth['hotel_ids'], true, 16, JSON_THROW_ON_ERROR)), true)) {
    invitation_fail(403, 'hotel_forbidden');
}
$key = ['hotel_id'=>$hotel];
foreach (['source','order_id'] as $field) {
    $value = $input[$field] ?? null;
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $value)) invitation_fail(400, 'invalid_key');
    $key[$field] = $value;
}
$action = $write ? ($input['action'] ?? 'upsert') : 'get';
$allowed = array_keys($key);
if ($write) $allowed[] = 'action';
if ($action === 'upsert') array_push($allowed, 'arrival', 'departure', 'guest_count');
if (($write && !in_array($action, ['upsert','cancel'], true)) || array_diff(array_keys($input), $allowed)) {
    invitation_fail(400, 'invalid_request');
}
$lookup = 'SELECT * FROM invitations WHERE hotel_id=:hotel_id AND source=:source AND order_id=:order_id';
$row = invitation_query($lookup, $key)->fetchArray(SQLITE3_ASSOC);
if ($action === 'upsert') {
    if (!invitation_query('SELECT id FROM hotels WHERE id=:hotel AND active=1', compact('hotel'))->fetchArray()) {
        invitation_fail(404, 'hotel_unavailable');
    }
    if ($row && $row['status'] === 'cancelled') invitation_fail(409, 'cancelled');
    $arrival = invitation_date($input['arrival'] ?? null);
    $departure = invitation_date($input['departure'] ?? null);
    $count = $input['guest_count'] ?? null;
    if ($arrival >= $departure || !is_int($count) || $count < 1 || $count > 10000) {
        invitation_fail(400, 'invalid_stay');
    }
    $expires = invitation_checkout($departure);
    if ($row && empty($row['party_mode']) && $expires>time() && $count < invitation_occupied((int)$row['id'])) invitation_fail(409, 'below_registered_count');
    if (!$row && $expires <= time()) invitation_fail(400, 'stay_expired');
    $stay = compact('arrival','departure','count','expires');
    if (!$row) {
        $token = strtr(base64_encode(random_bytes(12)), '+/', '-_');
        invitation_query('INSERT INTO invitations(hotel_id,source,order_id,arrival,departure,guest_count,expires_at,token)
            VALUES(:hotel_id,:source,:order_id,:arrival,:departure,:count,:expires,:token)',
            $key + $stay + compact('token'));
    } elseif ([$row['arrival'],$row['departure'],$row['guest_count']] !== [$arrival,$departure,$count]) {
        invitation_query('UPDATE invitations SET arrival=:arrival,departure=:departure,guest_count=:count,
            expires_at=:expires,revision=revision+1 WHERE id=:id', $stay + ['id'=>$row['id']]);
    }
} elseif (!$row) {
    invitation_fail(404, 'not_found');
} elseif ($action === 'cancel' && $row['status'] !== 'cancelled') {
    invitation_query("UPDATE invitations SET status='cancelled',revision=revision+1 WHERE id=:id", ['id'=>$row['id']]);
}
if ($write) $row = invitation_query($lookup, $key)->fetchArray(SQLITE3_ASSOC);
$data = array_intersect_key($row, array_flip(['id','arrival','departure','guest_count','status','revision','expires_at']));
$data['progress'] = invitation_progress($row['id']);
$data['expires_at']=min($data['expires_at'],invitation_checkout($data['departure']));
if ($data['status'] === 'active' && $data['expires_at'] <= time()) $data['status'] = 'expired';
if ($action === 'upsert' && $data['status'] === 'active') $data['url'] = invitation_url($row['token']);
$db->exec('COMMIT');
echo json_encode(['success'=>true, 'data'=>$data], JSON_UNESCAPED_SLASHES);