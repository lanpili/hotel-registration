<?php
declare(strict_types=1);

// Separate from hotel.sqlite: no webhook payloads, guest details, links or credentials.
function hx_queue(): SQLite3 {
    static $q;
    if ($q) return $q;
    $store = new SQLite3(PRIVATE_DIR.'/hostex.sqlite');
    $store->enableExceptions(true);
    $store->busyTimeout(1000);
    $store->exec("CREATE TABLE IF NOT EXISTS seen (digest TEXT PRIMARY KEY, received INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS seen_time ON seen(received);
        CREATE TABLE IF NOT EXISTS jobs (stay TEXT PRIMARY KEY, reservation TEXT NOT NULL,
            generation INTEGER NOT NULL DEFAULT 1, due INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
            state TEXT NOT NULL DEFAULT 'pending');
        CREATE INDEX IF NOT EXISTS jobs_due ON jobs(state,due);
        CREATE TABLE IF NOT EXISTS managed (stay TEXT PRIMARY KEY, reservation TEXT NOT NULL,
            hotel INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS scan (id INTEGER PRIMARY KEY, offset INTEGER DEFAULT 0,
            due INTEGER DEFAULT 0, failures INTEGER DEFAULT 0, last_scan INTEGER DEFAULT 0,
            last_success INTEGER DEFAULT 0);
        INSERT OR IGNORE INTO scan(id) VALUES(1)");
    return $q = $store;
}

function hx_exec(string $sql, array $args=[]): void {
    $stmt = hx_queue()->prepare($sql);
    foreach ($args as $name=>$v) $stmt->bindValue(':'.$name, $v, is_int($v)?SQLITE3_INTEGER:SQLITE3_TEXT);
    $stmt->execute()->finalize();
}

function hx_code(mixed $s): bool {
    return is_string($s) && preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D', $s) === 1;
}

function hx_receive(array $event): bool {
    $body=isset($event['reservation_code'])?$event:($event['data']??[]);
    $reservation = $body['reservation_code'] ?? null;
    $stay = $body['stay_code'] ?? null;
    $id = $event['event_id'] ?? null;
    if (!hx_code($reservation) || ($stay!==null && !hx_code($stay)) || ($id !== null && !hx_code($id))) {
        throw new InvalidArgumentException();
    }
    $stay ??= '@'.$reservation;
    $q = hx_queue();
    $q->exec('BEGIN IMMEDIATE');
    try {
        if ($id !== null) {
            hx_exec('DELETE FROM seen WHERE received<:cutoff', ['cutoff'=>time()-604800]);
            hx_exec('INSERT OR IGNORE INTO seen VALUES(:digest,:now)', ['digest'=>hash('sha256',$id),'now'=>time()]);
            if (!$q->changes()) {
                $q->exec('COMMIT');
                return false;
            }
        }
        // A webhook arriving mid-fetch must survive completion of the older generation.
        hx_exec("INSERT INTO jobs(stay,reservation,due) VALUES(:stay,:reservation,:now)
            ON CONFLICT(stay) DO UPDATE SET reservation=excluded.reservation, generation=generation+1,
            due=excluded.due, attempts=0, state='pending'", compact('stay','reservation')+['now'=>time()]);
        $q->exec('COMMIT');
        return true;
    } catch (Throwable $e) {
        $q->exec('ROLLBACK');
        throw $e;
    }
}

function hx_orders(array $params): array {
    $orders = hx_api('GET','reservations',$params+['limit'=>100])['reservations'] ?? null;
    if (!is_array($orders) || !array_is_list($orders)) throw new RuntimeException();
    return $orders;
}

function hx_current(string $reservation, string $stay): array {
    for ($offset=0; $offset<1000; $offset+=100) {
        $orders = hx_orders(['reservation_code'=>$reservation,'offset'=>$offset]);
        foreach ($orders as $r) {
            if (($r['reservation_code']??null)===$reservation && ($r['stay_code']??null)===$stay) return $r;
        }
        if (count($orders)<100) break;
    }
    // Missing is not cancelled: the notification may precede API visibility.
    throw new RuntimeException();
}

function hx_date(mixed $s): string {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$s,$m)
        || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) throw new RuntimeException();
    return $s;
}

// Mirror the 3.6 invitation API transaction without granting an external writer access.
function hx_invite(int $hotel, string $stay, array $order): ?string {
    global $db;
    $db->exec('BEGIN IMMEDIATE');
    try {
        $key = compact('hotel','stay');
        $old = rows("SELECT * FROM invitations WHERE hotel_id=:hotel AND source='hostex' AND order_id=:stay",$key)[0]??null;
        $token = $old['token']??null;
        if ($order['status']==='cancelled') {
            if ($old && $old['status']==='active') {
                query("UPDATE invitations SET status='cancelled',revision=revision+1 WHERE id=:id",['id'=>$old['id']]);
            }
        } else {
            if (!rows('SELECT id FROM hotels WHERE active=1 AND id=:hotel',compact('hotel'))) throw new RuntimeException();
            $arrival = hx_date($order['check_in_date']??null);
            $departure = hx_date($order['check_out_date']??null);
            $count = $order['number_of_guests']??null;
            $expires = strtotime($departure.' +1 day');
            if ($arrival >= $departure || !is_int($count) || $count<1 || $count>10000) throw new RuntimeException();
            if ($expires<=time()) {
                $db->exec('COMMIT');
                return null;
            }
            if ($old && ($old['status']!=='active' || $count<invitation_progress($old['id']))) throw new RuntimeException();
            $values = compact('arrival','departure','count','expires');
            if (!$old) {
                $token = strtr(base64_encode(random_bytes(12)),'+/','-_');
                query("INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
                    VALUES(:hotel,'hostex',:stay,:token,:arrival,:departure,:count,:expires)",$key+$values+compact('token'));
            } elseif ([$old['arrival'],$old['departure'],$old['guest_count']]!==[$arrival,$departure,$count]) {
                query('UPDATE invitations SET arrival=:arrival,departure=:departure,guest_count=:count,
                    expires_at=:expires,revision=revision+1 WHERE id=:id',$values+['id'=>$old['id']]);
            }
        }
        $db->exec('COMMIT');
        return $token;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function hx_field(array $data): ?string {
    if (!array_key_exists('custom_fields',$data) || !is_array($data['custom_fields']??[])) throw new RuntimeException();
    return $data['custom_fields']['registration_link']??null;
}

// Only revoke a previous hotel binding recorded by this connector. A coincident
// order_id in a different hotel must never authorize cross-hotel updates.
function hx_previous(string $stay, string $reservation): int {
    $stmt = hx_queue()->prepare('SELECT hotel FROM managed WHERE stay=:stay AND reservation=:reservation');
    $stmt->bindValue(':stay',$stay,SQLITE3_TEXT);
    $stmt->bindValue(':reservation',$reservation,SQLITE3_TEXT);
    return (int)($stmt->execute()->fetchArray(SQLITE3_NUM)[0]??0);
}

function hx_sync_job(array $job, array $config): void {
    $stay = $job['stay'];
    if(str_starts_with($stay,'@')){
        $found=[];
        for($offset=0;$offset<1000;$offset+=100){
            $batch=hx_orders(['reservation_code'=>$job['reservation'],'offset'=>$offset]);
            foreach($batch as $row){
                if(($row['reservation_code']??null)!==$job['reservation'])continue;
                if(!hx_code($row['stay_code']??null))throw new RuntimeException();
                $found[$row['stay_code']]=$row['stay_code'];
            }
            if(count($batch)<100)break;
        }
        if(!$found || $offset>=1000)throw new RuntimeException();
        foreach($found as $code)hx_receive(['reservation_code'=>$job['reservation'],'stay_code'=>$code]);
        return;
    }
    $order = hx_current($job['reservation'],$stay);
    $property = $order['property_id']??null;
    if (!is_int($property) && !is_string($property)) throw new RuntimeException();
    $hotel = (int)($config['mapping'][$property]??0);
    if (!in_array($order['status']??null,['accepted','cancelled'],true)) return;
    $reservation = $job['reservation'];
    $previous = hx_previous($stay,$reservation);
    if ($previous && $previous!==$hotel) {
        hx_invite($previous,$stay,['status'=>'cancelled']);
        hx_exec('DELETE FROM managed WHERE stay=:stay',compact('stay'));
    }
    if (!$hotel) return;
    $token = hx_invite($hotel,$stay,$order);
    if (!$token) return;
    if ($order['status']==='accepted') {
        $expires = strtotime($order['check_out_date'].' +1 day');
        hx_exec('INSERT OR REPLACE INTO managed VALUES(:stay,:reservation,:hotel,:expires)',
            compact('stay','reservation','hotel','expires'));
    }
    $path = 'reservations/'.rawurlencode($stay).'/custom_fields';
    $link = $config['base_url'].'?r='.$token;
    // PATCH emits reservation_updated. The list endpoint can lag the field endpoint.
    $current = hx_field(hx_api('GET',$path));
    $cancel = $order['status']==='cancelled';
    if ($cancel ? $current!==$link : $current===$link) return;
    $target = $cancel ? null : $link;
    hx_api('PATCH',$path,['custom_fields'=>['registration_link'=>$target]]);
    if (hx_field(hx_api('GET',$path))!==$target) throw new RuntimeException();
}

function hx_run(int $limit, bool $scan=false): void {
    $config = hx_config();
    if (empty($config['enabled'])) return;
    $lock = fopen(PRIVATE_DIR.'/hostex.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
    try {
        // Do not change credentials/mappings between reading a stay and patching it.
        $adminLock = fopen((function_exists('hx_dir') ? hx_dir(true) : PRIVATE_DIR).'/admin.lock','c');
        if (!$adminLock || !flock($adminLock,LOCK_SH|LOCK_NB) || hx_config()!==$config) return;
        $q = hx_queue();
        $deadline = time()+20;
        if ($scan) hx_scan($config);
        for ($i=0; $i<$limit && time()<$deadline; ++$i) {
            $job = $q->querySingle("SELECT * FROM jobs WHERE state='pending' AND due<=".time()." ORDER BY due,rowid LIMIT 1",true);
            if (!$job) break;
            $key = ['stay'=>$job['stay'],'generation'=>$job['generation']];
            try {
                hx_sync_job($job,$config);
            } catch (Throwable) {
                $tries = $job['attempts']+1;
                hx_exec('UPDATE jobs SET state=:state,attempts=:tries,due=:due WHERE stay=:stay AND generation=:generation',
                    $key+['state'=>$tries>=6?'failed':'pending','tries'=>$tries,'due'=>time()+30*2**$tries]);
                continue;
            }
            hx_exec('DELETE FROM jobs WHERE stay=:stay AND generation=:generation',$key);
            hx_exec('UPDATE scan SET last_success=:now',['now'=>time()]);
        }
    } finally {
        fclose($lock);
    }
}

// Page once per visit/invocation. Queue identifiers only; a fresh exact fetch
// before any change keeps old pages from undoing newer webhook updates.
function hx_scan(array $config): void {
    $q = hx_queue();
    $scan = $q->querySingle('SELECT * FROM scan WHERE id=1',true);
    if ($scan['due']>time()) return;
    try {
        hx_exec('DELETE FROM managed WHERE expires<=:now',['now'=>time()]);
        $orders = hx_orders(['start_check_out_date'=>date('Y-m-d',strtotime('-7 days')),
            'end_check_out_date'=>date('Y-m-d',strtotime('+1 year')), 'offset'=>$scan['offset']]);
        foreach ($orders as $order) {
            $stay = $order['stay_code']??null;
            $reservation = $order['reservation_code']??null;
            $hotel = (int)($config['mapping'][$order['property_id']??'']??0);
            if (!hx_code($stay) || !hx_code($reservation)) continue;
            $previous = hx_previous($stay,$reservation);
            if (!$hotel && !$previous) continue;
            $status = $order['status']??null;
            if (!in_array($status,['accepted','cancelled'],true)) continue;
            $old = rows("SELECT * FROM invitations WHERE source='hostex' AND order_id=:stay AND hotel_id=:hotel",
                compact('stay','hotel'))[0]??null;
            $matches = $old && ($order['custom_fields']['registration_link']??null)===$config['base_url'].'?r='.$old['token'];
            if ($status==='cancelled') {
                if ((!$previous && !$old) || ($old && $old['status']==='cancelled' && !$matches)) continue;
            } elseif (($order['check_out_date']??'')<date('Y-m-d') ||
                ($matches && $old['status']==='active' && $old['arrival']===($order['check_in_date']??null)
                && $old['departure']===$order['check_out_date'] && $old['guest_count']===($order['number_of_guests']??null))) {
                continue;
            }
            // Never reset an outstanding retry's backoff or exhausted attempt budget.
            hx_exec('INSERT OR IGNORE INTO jobs(stay,reservation,due) VALUES(:stay,:reservation,:now)',
                compact('stay','reservation')+['now'=>time()]);
        }
        if (count($orders)<100) {
            hx_exec('UPDATE scan SET offset=0,due=:due,failures=0,last_scan=:now',['due'=>time()+1800,'now'=>time()]);
        } else {
            hx_exec('UPDATE scan SET offset=offset+100,due=:now,failures=0',['now'=>time()]);
        }
    } catch (Throwable) {
        hx_exec('UPDATE scan SET failures=failures+1,due=:due',['due'=>time()+min(1800,60*2**min(5,$scan['failures']))]);
    }
}

function hx_health(): array {
    $q = hx_queue();
    return $q->querySingle("SELECT last_scan,last_success,failures AS scan_failures,
        (SELECT count(*) FROM jobs WHERE state='pending') AS pending,
        (SELECT count(*) FROM jobs WHERE state='failed') AS failed,
        (SELECT coalesce(max(received),0) FROM seen) AS last_webhook FROM scan WHERE id=1",true);
}

function hx_tick(): void {
    static $scheduled=false;
    if ($scheduled) return;
    $scheduled=true;
    register_shutdown_function(static function () {
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { hx_run(2,true); } catch (Throwable) { /* never break the admin response */ }
    });
}
