<?php
declare(strict_types=1);
require_once __DIR__.'/integration.php';
require_once __DIR__.'/hostex.php';
require_once __DIR__.'/hostex_sync.php';

// A one-row response is authoritative only when pagination agrees.
function hx_direct_single(array $meta): bool {
    foreach ($meta as $key=>$value) {
        $valid = match ($key) {
            'reservations' => true,
            'pagination','paging' => is_array($value) && hx_direct_single($value),
            'total','count','total_count','total_pages','page','current_page','pages' => $value===1,
            'offset' => $value===0,
            'limit','page_size','per_page' => is_int($value) && $value>1,
            'has_more','has_next','has_next_page','next','next_page','next_offset','next_cursor' =>
                in_array($value,[null,false,0,''],true),
            default => false,
        };
        if (!$valid) return false;
    }
    return true;
}

// Fixed windows, anchored at the first attempt. Count malformed requests too.
function hx_direct_allowed(): bool {
    $store = new SQLite3(PRIVATE_DIR.'/hostex-direct-rate.sqlite');
    $store->enableExceptions(true);
    $store->busyTimeout(1000);
    $store->exec('CREATE TABLE IF NOT EXISTS attempts (bucket TEXT PRIMARY KEY, hits INTEGER, expires INTEGER)');
    $ip = @inet_pton($_SERVER['REMOTE_ADDR']??'') ?: 'unknown';
    $now = time();
    $store->exec('BEGIN IMMEDIATE');
    try {
        $store->exec('DELETE FROM attempts WHERE expires<='.$now);
        $increment = $store->prepare('INSERT INTO attempts VALUES (:bucket,1,:expires)
            ON CONFLICT(bucket) DO UPDATE SET hits=hits+1');
        $read = $store->prepare('SELECT hits FROM attempts WHERE bucket=:bucket');
        $allowed = true;
        foreach (['all'=>60,hash('sha256',$ip)=>10] as $bucket=>$limit) {
            $increment->bindValue(':bucket',$bucket,SQLITE3_TEXT);
            $increment->bindValue(':expires',$now+60,SQLITE3_INTEGER);
            $increment->execute()->finalize();
            $read->bindValue(':bucket',$bucket,SQLITE3_TEXT);
            if ($read->execute()->fetchArray(SQLITE3_NUM)[0]>$limit) {
                $allowed = false;
                break;
            }
        }
        $store->exec('COMMIT');
        return $allowed;
    } finally {
        $store->close();
    }
}

function hx_direct_resolve(mixed $code): ?array {
    $config = hx_config();
    if (($config['direct']??null)!==true || ($config['enabled']??null)!==false) return null;
    if (!hx_direct_allowed() || !hx_code($code)) return null;

    // Same lock order as hx_run. Serialize the GET itself, not just the upsert:
    // otherwise a slow response could overwrite a more recent reservation.
    $worker = fopen(PRIVATE_DIR.'/hostex.lock','c');
    $admin = null;
    try {
        if (!$worker || !flock($worker,LOCK_EX|LOCK_NB)) throw new RuntimeException('hostex_busy');
        $admin = fopen(hx_dir(true).'/admin.lock','c');
        if (!$admin || !flock($admin,LOCK_SH|LOCK_NB)) throw new RuntimeException('hostex_busy');
        if (hx_config()!==$config) return null;
        return hx_direct_lookup($code,$config);
    } finally {
        if ($admin) fclose($admin);
        if ($worker) fclose($worker);
    }
}

function hx_direct_lookup(string $code, array $config): ?array {
    $data = hx_api('GET','reservations',['reservation_code'=>$code,'offset'=>0,'limit'=>100]);
    $orders = $data['reservations']??null;
    if (!is_array($orders) || !array_is_list($orders)) throw new RuntimeException('hostex_response');
    if (count($orders)!==1 || !hx_direct_single($data)) return null;
    $order = $orders[0];
    if (($order['reservation_code']??null)!==$code || ($order['status']??null)!=='accepted') return null;
    $stay = $order['stay_code']??null;
    $property = $order['property_id']??null;
    if (!hx_code($stay) || !(is_int($property) || is_string($property))) return null;
    $hotel = $config['mapping'][$property]??null;
    if (!is_int($hotel) || $hotel<1 || !rows('SELECT id FROM hotels WHERE id=:hotel AND active=1',compact('hotel'))) return null;
    // Never move a stay to a different hotel or resurrect a revoked link.
    $bindings = rows("SELECT hotel_id,token FROM invitations WHERE source='hostex' AND order_id=:stay",compact('stay'));
    foreach ($bindings as $binding) {
        if ($binding['hotel_id']!==$hotel || !invitation_resolve($binding['token'])) return null;
    }
    if (hx_config()!==$config) return null;
    $token = hx_invite($hotel,$stay,$order);
    return $token===null ? null : invitation_resolve($token);
}
