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
        CREATE TABLE IF NOT EXISTS reservation_outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,
            scope TEXT NOT NULL, reservation TEXT NOT NULL, stay TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS jobs (stay TEXT PRIMARY KEY, reservation TEXT NOT NULL,
            generation INTEGER NOT NULL DEFAULT 1, due INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
            state TEXT NOT NULL DEFAULT 'pending');
        CREATE INDEX IF NOT EXISTS jobs_due ON jobs(state,due);
        CREATE TABLE IF NOT EXISTS managed (stay TEXT PRIMARY KEY, reservation TEXT NOT NULL,
            hotel INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS link_checks(stay TEXT PRIMARY KEY, checked INTEGER NOT NULL);
        CREATE TRIGGER IF NOT EXISTS link_checks_cleanup AFTER DELETE ON managed BEGIN
            DELETE FROM link_checks WHERE stay=OLD.stay;
        END;
        CREATE TABLE IF NOT EXISTS scan (id INTEGER PRIMARY KEY, offset INTEGER DEFAULT 0,
            due INTEGER DEFAULT 0, failures INTEGER DEFAULT 0, last_scan INTEGER DEFAULT 0,
            last_success INTEGER DEFAULT 0);
        INSERT OR IGNORE INTO scan(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS scan_progress (id INTEGER PRIMARY KEY, first_day TEXT DEFAULT '',
            horizon TEXT DEFAULT '', succeeded INTEGER DEFAULT 0, scan_error TEXT DEFAULT '', job_error TEXT DEFAULT '');
        INSERT OR IGNORE INTO scan_progress(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS scan_phase(id INTEGER PRIMARY KEY, arrival INTEGER DEFAULT 0, origin TEXT DEFAULT '');
        INSERT OR IGNORE INTO scan_phase(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS near_scan(id INTEGER PRIMARY KEY, first_day TEXT DEFAULT '',
            offset INTEGER DEFAULT 0, due INTEGER DEFAULT 0, failures INTEGER DEFAULT 0,
            last_near INTEGER DEFAULT 0, near_error TEXT DEFAULT '');
        INSERT OR IGNORE INTO near_scan(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS worker_health(id INTEGER PRIMARY KEY,last_worker INTEGER DEFAULT 0);
        INSERT OR IGNORE INTO worker_health(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS webhook_priority(stay TEXT PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS near_priority(stay TEXT PRIMARY KEY);
        CREATE TRIGGER IF NOT EXISTS near_cleanup AFTER DELETE ON jobs BEGIN
            DELETE FROM near_priority WHERE stay=OLD.stay;
        END;
        CREATE TRIGGER IF NOT EXISTS jobs_cleanup AFTER DELETE ON jobs BEGIN
            DELETE FROM webhook_priority WHERE stay=OLD.stay;
        END");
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

function hx_reservation_body(array $event): array {
    if (isset($event['reservation_code'])) return $event;
    return is_array($event['data']??null) ? $event['data'] : [];
}

function hx_receive(array $event, ?array $authenticated=null): bool {
    $body=hx_reservation_body($event);
    $reservation = $body['reservation_code'] ?? null;
    $stay = $body['stay_code'] ?? null;
    $id = $event['event_id'] ?? null;
    if (!hx_code($reservation) || ($stay!==null && !hx_code($stay)) || ($id !== null && !hx_code($id))) {
        throw new InvalidArgumentException();
    }
    $scope=null;
    if ($authenticated && ($event['event']??null)==='reservation_updated' && $stay!==null) {
        require_once __DIR__.'/relay.php';
        $scope=relay_scope($authenticated);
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
        hx_exec('INSERT OR IGNORE INTO webhook_priority(stay) VALUES(:stay)',compact('stay'));
        if ($scope!==null) {
            hx_exec('INSERT INTO reservation_outbox(scope,reservation,stay) VALUES(:scope,:reservation,:stay)',
                compact('scope','reservation','stay'));
        }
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
    throw new RuntimeException('hostex_missing');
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
            $expires = invitation_checkout($departure);
            if ($arrival >= $departure || !is_int($count) || $count<1 || $count>10000) throw new RuntimeException();
            if (!$old && $expires<=time()) {
                $db->exec('COMMIT');
                return null;
            }
            // The booking can shrink below registrations already on file. Commit
            // the new limit and invalidate stale forms before attempting writeback.
            if ($old && $old['status']!=='active') throw new RuntimeException();
            $values = compact('arrival','departure','count','expires');
            if (!$old) {
                $token = strtr(base64_encode(random_bytes(12)),'+/','-_');
                $mode = (int)($count<=10);
                query("INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at,party_mode)
                    VALUES(:hotel,'hostex',:stay,:token,:arrival,:departure,:count,:expires,:mode)",
                    $key+$values+compact('token','mode'));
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

function hx_progress_enabled(array $config): bool {
    return ($config['enabled']??false)===true && empty($config['direct']) && ($config['progress']??false)===true;
}

function hx_progress_fields(int $id, int $count): ?array {
    $n = invitation_progress($id);
    // A later booking increase does not undo a filed representative roster.
    $form = $n && function_exists('party_form') ? party_form($id) : null;
    $count = $form && $form['submitted_total']===$n && party_booking($form)
        ? $n : party_progress_total($id,$count);
    // A legacy overage is a review case, not a completed party. Keep both
    // numbers visible; never publish negative places or discard a registrant.
    if ($n>$count && rows('SELECT party_mode FROM invitations WHERE id=:id',compact('id'))[0]['party_mode']) return null;
    $complete=$n===$count;
    return ['registration_status'=>$n===0?'pending':($complete?'complete':'partial'),
        'registration_progress'=>"$n/$count", 'registration_remaining'=>(string)max(0,$count-$n)];
}

function hx_needs_progress(array $config, array $order, array $old, int $previous): bool {
    if ($previous!==$old['hotel_id']) return true; // Restore missing queue bindings even in link-only mode.
    if (!hx_progress_enabled($config) || invitation_checkout($old['departure'])<=time()) return false;
    $fields = hx_progress_fields($old['id'],$old['guest_count']);
    if ($fields===null) return true; // Let the job handle capacity conflicts, not the whole page.
    foreach ($fields as $key=>$value) {
        if (($order['custom_fields'][$key]??null)!==$value) return true;
    }
    return ($config['tags']??false)===true && (bool)hx_tag_changes($order,hx_tag_status($order,$fields));
}

function hx_tag_status(array $order, array $fields): string {
    $n = (int)$fields['registration_progress'];
    $booked = $order['number_of_guests'];
    // A split registration below capacity is still in progress. A filed party
    // can be complete on the site while its size differs from the booking.
    if ($n>$booked || ($fields['registration_status']==='complete' && $n!==$booked)) return 'review';
    return $fields['registration_status'];
}

function hx_tag_changes(array $order, string $status): array {
    $labels = ['pending'=>'未登记','partial'=>'部分登记','review'=>'人数待核对','complete'=>'登记完成'];
    $tags = [];
    foreach ($order['tags']??[] as $tag) {
        $name = is_string($tag) ? $tag : ($tag['tag_name']??$tag['name']??null);
        if (is_string($name)) $tags[] = $name;
    }
    $changes = [];
    foreach ($labels as $key=>$name) {
        if ($key!==$status && in_array($name,$tags,true)) $changes['DELETE'][] = $name;
    }
    if (!in_array($labels[$status],$tags,true)) $changes['POST'][] = $labels[$status];
    return $changes;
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
        if(!$found || $offset>=1000)throw new RuntimeException('hostex_missing');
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
    $retire = $order['status']==='cancelled' || invitation_checkout($order['check_out_date'])<=time();
    if (!$retire) {
        $expires = invitation_checkout($order['check_out_date']);
        hx_exec('INSERT OR REPLACE INTO managed VALUES(:stay,:reservation,:hotel,:expires)',
            compact('stay','reservation','hotel','expires'));
    } else {
        hx_exec('DELETE FROM managed WHERE stay=:stay AND reservation=:reservation AND hotel=:hotel',
            compact('stay','reservation','hotel'));
    }
    $path = 'reservations/'.rawurlencode($stay).'/custom_fields';
    $link = $config['base_url'].'?r='.$token;
    // PATCH emits reservation_updated. The list endpoint can lag the field endpoint.
    $data = hx_api('GET',$path);
    $current = hx_field($data);
    // Cancellation and early checkout both invalidate the local link first.
    // Never clear an unrelated link, even if the list view still shows ours.
    if ($retire && $current!==$link) return;
    $target = ['registration_link'=>$retire ? null : $link];
    $progress = [];
    if (!$retire && hx_progress_enabled($config)) {
        $id = rows("SELECT id FROM invitations WHERE hotel_id=:hotel AND source='hostex' AND order_id=:stay",
            compact('hotel','stay'))[0]['id'];
        $progress = hx_progress_fields($id,$order['number_of_guests']);
        $target += $progress ?? [];
    }
    $changes = array_filter($target,static fn($v,$k)=>($data['custom_fields'][$k]??null)!==$v,ARRAY_FILTER_USE_BOTH);
    if ($changes) {
        hx_api('PATCH',$path,['custom_fields'=>$changes]);
        $verified = hx_api('GET',$path);
        hx_field($verified);
        foreach ($target as $key=>$value) {
            if (($verified['custom_fields'][$key]??null)!==$value) throw new RuntimeException('hostex_verify');
        }
    }
    // Only an exact stay-field read, not a list projection or a successful
    // webhook handoff, proves the link was present.
    if (!$retire) hx_exec('INSERT OR REPLACE INTO link_checks VALUES(:stay,:now)',
        ['stay'=>$stay,'now'=>time()]);
    if ($progress===null) throw new RuntimeException('hostex_progress_conflict');
    if (isset($target['registration_status']) && ($config['tags']??false)===true) {
        $status = hx_tag_status($order,$target);
        $updates = hx_tag_changes($order,$status);
        foreach ($updates as $method=>$names) {
            foreach ($names as $name) hx_api($method,'reservations/'.rawurlencode($stay).'/tags',['tag_name'=>$name]);
        }
        if ($updates && hx_tag_changes(hx_current($reservation,$stay),$status)) throw new RuntimeException('hostex_verify');
    }
}

function hx_reason(Throwable $e, string $fallback): string {
    $code = $e->getMessage();
    return preg_match('/^hostex_(?:http_(?:0|[1-5][0-9]{2})|transport|api|response|request|missing|progress_conflict|verify)$/D',$code)
        ? $code : $fallback;
}

function hx_manual_sync(): void {
    hx_run(20,true,true);
}

// The worker lock excludes job completion during this cross-database handoff.
// A crash after enqueue is replay-safe; a newer local generation stays dirty.
function hx_drain_dirty(): void {
    if (!rows("SELECT 1 FROM sqlite_master WHERE type='table' AND name='hostex_dirty'")) return;
    $now = time();
    $dirty = rows("SELECT d.invitation_id,d.generation,i.order_id AS stay,i.hotel_id AS hotel
        FROM hostex_dirty d JOIN invitations i ON i.id=d.invitation_id
        WHERE i.source='hostex' AND i.status='active' AND i.expires_at>:now",compact('now'));
    foreach ($dirty as $row) {
        hx_exec("INSERT INTO jobs(stay,reservation,due)
            SELECT stay,reservation,:now FROM managed WHERE stay=:stay AND hotel=:hotel AND expires>:now
            ON CONFLICT(stay) DO UPDATE SET due=jobs.due
            WHERE jobs.reservation=excluded.reservation AND jobs.state='pending'",
            ['now'=>$now,'stay'=>$row['stay'],'hotel'=>$row['hotel']]);
        if (hx_queue()->changes()) {
            hx_exec('INSERT OR IGNORE INTO webhook_priority(stay) VALUES(:stay)',['stay'=>$row['stay']]);
            query('DELETE FROM hostex_dirty WHERE invitation_id=:id AND generation=:generation',
                ['id'=>$row['invitation_id'],'generation'=>$row['generation']]);
        }
    }
}

// Provider-wide errors must not burn the remaining queue's retry budgets.
function hx_pause_batch(?string $reason): bool {
    return $reason!==null && preg_match('/^hostex_(?:http_(?:0|401|403|429|5[0-9]{2})|transport)$/D',$reason)===1;
}

function hx_run(int $limit, bool $scan=false, bool $manual=false, bool $urgentOnly=false, ?string $retryStay=null): bool {
    $config = hx_config();
    if (empty($config['enabled']) || !empty($config['direct'])) {
        if ($retryStay!==null) throw new RuntimeException('hostex_disabled');
        return false;
    }
    $lock = fopen(PRIVATE_DIR.'/hostex.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
        if ($manual) throw new RuntimeException('hostex_busy');
        return false;
    }
    try {
        // Do not change credentials/mappings between reading a stay and patching it.
        $adminLock = fopen((function_exists('hx_dir') ? hx_dir(true) : PRIVATE_DIR).'/admin.lock','c');
        if (!$adminLock || !flock($adminLock,LOCK_SH|LOCK_NB) || hx_config()!==$config) {
            if ($manual) throw new RuntimeException('hostex_busy');
            return false;
        }
        $q = hx_queue();
        if ($retryStay!==null) {
            hx_retry_known($retryStay,$config);
            return false;
        }
        if ($manual) {
            hx_exec("UPDATE jobs SET attempts=0,due=:now,state='pending' WHERE state='failed'",['now'=>time()]);
            hx_exec('UPDATE scan SET due=0');
        }
        // Reissued links use the same durable marker. Progress and tag writes
        // remain separately gated inside hx_sync_job.
        hx_drain_dirty();
        $deadline = time()+20;
        if ($scan) {
            // Process events first, but reserve capacity for scheduled work.
            $urgent=hx_process_jobs($config,min(3,$limit),time()+4,true);
            if ($urgent===null) return false;
            $limit -= $urgent;
            $pause=false;
            $until = min($deadline,time()+4);
            for ($page=0; $page<4 && time()<$until; ++$page) {
                if (!hx_near_scan($config,$pause)) break;
            }
            if ($pause) return false;
            // Bound each pass independently, sharing the same wall-clock budget.
            $pages = [0,0];
            while (time()<$until) {
                $phase = $q->querySingle('SELECT arrival FROM scan_phase WHERE id=1');
                if (++$pages[$phase]>16 || !hx_scan($config,$pause)) break;
            }
            if ($pause) return false;
        }
        if (hx_process_jobs($config,$limit,$deadline,$urgentOnly)===null) return false;
        // Only a scheduled worker consumes this hint. Never restart a finished scan.
        if (!$scan || $manual) return false;
        $now=time();
        return (bool)$q->querySingle("SELECT EXISTS(SELECT 1 FROM jobs WHERE state='pending' AND due<=$now)
            OR EXISTS(SELECT 1 FROM scan WHERE due<=$now)
            OR EXISTS(SELECT 1 FROM near_scan WHERE due<=$now)");
    } finally {
        fclose($lock);
    }
}

function hx_enqueue_orders(array $orders, array $config, bool $near=false): void {
    $midnight = (new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo')))->getTimestamp();
    $checked = hx_queue()->prepare('SELECT checked FROM link_checks WHERE stay=:stay');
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
        } elseif (invitation_checkout($order['check_out_date']??'')<=time()) {
            // A shortened stay can move behind the scan date. Reconcile existing
            // bindings, but never create an invitation for historical stays.
            if (!$previous && (!$old || ($old['expires_at']<=time() && !$matches))) continue;
        } elseif ($matches && $old['status']==='active' && $old['arrival']===($order['check_in_date']??null)
            && $old['departure']===$order['check_out_date'] && $old['guest_count']===($order['number_of_guests']??null)
            && !hx_needs_progress($config,$order,$old,$previous)) {
            // A stale list can also show a link which the field endpoint lost.
            $checked->bindValue(':stay',$stay,SQLITE3_TEXT);
            if (($checked->execute()->fetchArray(SQLITE3_NUM)[0]??0)>=$midnight) continue;
        }
        // Never reset an outstanding retry's backoff or exhausted attempt budget.
        hx_exec('INSERT OR IGNORE INTO jobs(stay,reservation,due) VALUES(:stay,:reservation,:now)',
            compact('stay','reservation')+['now'=>time()]);
        if ($near) hx_exec('INSERT OR IGNORE INTO near_priority VALUES(:stay)',compact('stay'));
    }
}

function hx_next_full(int $now): int {
    $local = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Tokyo'));
    $slot = $local->setTime(3,0);
    return ($slot>$local ? $slot : $slot->modify('+1 day'))->getTimestamp();
}

// Independent cursor: a throttled annual page must not block imminent arrivals.
function hx_near_scan(array $config, bool &$pause=false): bool {
    $scan = hx_queue()->querySingle('SELECT * FROM near_scan WHERE id=1',true);
    if ($scan['due']>time()) return false;
    $start = new DateTimeImmutable($scan['first_day'] ?: 'today',new DateTimeZone('Asia/Tokyo'));
    if (!$scan['first_day']) hx_exec('UPDATE near_scan SET first_day=:day',['day'=>$start->format('Y-m-d')]);
    try {
        $orders = hx_orders(['start_check_in_date'=>$start->format('Y-m-d'),
            'end_check_in_date'=>$start->modify('+6 days')->format('Y-m-d'),'offset'=>$scan['offset']]);
        hx_enqueue_orders($orders,$config,true);
        $more = count($orders)===100;
        if ($more) {
            hx_exec("UPDATE near_scan SET offset=offset+100,due=0,failures=0,near_error=''");
        } else {
            hx_exec("UPDATE near_scan SET offset=0,first_day='',last_near=:now,due=:now+3600,
                failures=0,near_error=''",['now'=>time()]);
        }
        return $more;
    } catch (Throwable $e) {
        $pause=hx_pause_batch($e->getMessage());
        hx_exec('UPDATE near_scan SET failures=failures+1,due=:due,near_error=:error',
            ['due'=>time()+min(1800,60*2**min(5,$scan['failures'])),'error'=>hx_reason($e,'hostex_scan')]);
        return false;
    }
}

// A 3.7.0 offset belongs to the entire year, never to a single window.
// Pin both boundaries before I/O; a retry after midnight must use the same page.
function hx_scan(array $config, bool &$pause=false): bool {
    $q = hx_queue();
    $scan = $q->querySingle('SELECT * FROM scan JOIN scan_progress USING(id) JOIN scan_phase USING(id) WHERE id=1',true);
    if ($scan['due']>time()) return false;
    try {
        if (!$scan['first_day']) {
            $today = new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo'));
            $scan['origin'] = $today->format('Y-m-d');
            hx_exec('UPDATE scan_phase SET origin=:origin',['origin'=>$scan['origin']]);
            $scan['first_day'] = $today->modify('-7 days')->format('Y-m-d');
            $scan['horizon'] = $today->modify('+1 year')->format('Y-m-d');
            $scan['offset'] = 0;
            hx_exec('UPDATE scan SET offset=0');
            hx_exec('UPDATE scan_progress SET first_day=:start,horizon=:end',
                ['start'=>$scan['first_day'],'end'=>$scan['horizon']]);
            hx_exec('DELETE FROM managed WHERE expires<=:now',['now'=>time()]);
        }
        $end = min($scan['horizon'], date('Y-m-d',strtotime($scan['first_day'].' +27 days')));
        // Retain the checkout pass for in-house and shortened stays. The
        // arrival pass has no checkout bound, including at the anniversary.
        $column = $scan['arrival'] ? 'check_in_date' : 'check_out_date';
        $orders = hx_orders(['start_'.$column=>$scan['first_day'],
            'end_'.$column=>$end,'offset'=>$scan['offset']]);
        hx_enqueue_orders($orders,$config);
        // Job inserts are replay-safe. Advance both cursor components atomically.
        $full = count($orders)===100;
        $boundary = !$full && $end===$scan['horizon'];
        $done = $boundary && $scan['arrival'];
        $next = $full ? $scan['first_day'] : date('Y-m-d',strtotime($end.' +1 day'));
        $q->exec('BEGIN IMMEDIATE');
        try {
            if ($boundary) {
                // Old in-flight checkout scans have no recorded origin.
                $next = $scan['origin'] ?: date('Y-m-d',strtotime($scan['horizon'].' -1 year -1 day'));
                hx_exec('UPDATE scan_phase SET arrival=:arrival',['arrival'=>(int)!$done]);
            }
            hx_exec("UPDATE scan_progress SET first_day=:next, scan_error=''",['next'=>$done?'':$next]);
            hx_exec('UPDATE scan SET offset=:offset,due=:due,failures=0,
                last_scan=CASE WHEN :done THEN :now ELSE last_scan END',
                ['offset'=>$full?$scan['offset']+100:0,'due'=>$done?hx_next_full(time()):0,'done'=>(int)$done,'now'=>time()]);
            $q->exec('COMMIT');
        } catch (Throwable $e) {
            $q->exec('ROLLBACK');
            throw $e;
        }
        return !$done;
    } catch (Throwable $e) {
        $pause=hx_pause_batch($e->getMessage());
        hx_exec('UPDATE scan_progress SET scan_error=:error',['error'=>hx_reason($e,'hostex_scan')]);
        hx_exec('UPDATE scan SET failures=failures+1,due=:due',['due'=>time()+min(1800,60*2**min(5,$scan['failures']))]);
        return false;
    }
}

function hx_health(?SQLite3 $q=null): array {
    $q ??= hx_queue();
    $now=time();
    $today=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo')))->getTimestamp();
    $health = $q->querySingle("SELECT last_scan,last_success,last_near,
        (SELECT COUNT(*) FROM managed WHERE expires>$now) AS linked,
        (SELECT COUNT(*) FROM managed JOIN link_checks USING(stay) WHERE expires>$now AND checked>=$today) AS verified_today,
        (SELECT COUNT(*) FROM jobs WHERE state='pending' AND due<=$now) AS ready,
        (scan_progress.first_day<>'') AS full_scanning,
        (SELECT coalesce(max(checked),0) FROM link_checks) AS last_verified,near_scan.due AS next_near,scan.due AS next_full,
        scan.failures+near_scan.failures AS scan_failures, (SELECT last_worker FROM worker_health WHERE id=1) AS last_worker,
        succeeded,(scan_progress.first_day<>'' OR near_scan.first_day<>'') AS scanning,
        coalesce(nullif(near_error,''),nullif(scan_error,''),CASE WHEN EXISTS(SELECT 1 FROM jobs WHERE attempts>0)
            THEN job_error ELSE '' END) AS last_error,
        (SELECT coalesce(min(due),0) FROM (
            SELECT due FROM jobs WHERE state='pending' AND attempts>0
            UNION ALL SELECT due FROM scan WHERE failures>0
            UNION ALL SELECT due FROM near_scan WHERE failures>0)) AS next_retry,
        (SELECT count(*) FROM jobs WHERE state='pending') AS pending,
        (SELECT count(*) FROM jobs WHERE state='failed') AS failed,
        (SELECT coalesce(max(received),0) FROM seen) AS last_webhook FROM scan JOIN scan_progress USING(id) JOIN near_scan USING(id) WHERE id=1",true);
    $health['scanning'] = (bool)$health['scanning'];
    return $health;
}

function hx_process_jobs(array $config, int $limit, int $deadline, bool $urgentOnly): ?int {
    $q = hx_queue();
    for ($i=0; $i<$limit && time()<$deadline; ++$i) {
        // Every fourth slot preserves progress for older work during event bursts.
        $priority = $i%4===3 ? '' : '(stay IN (SELECT stay FROM webhook_priority)) DESC,
            (stay IN (SELECT stay FROM near_priority)) DESC,';
        $filter = $urgentOnly ? 'AND stay IN (SELECT stay FROM webhook_priority)' : '';
        $job = $q->querySingle("SELECT * FROM jobs WHERE state='pending' {$filter} AND due<=".time()." ORDER BY {$priority}due,rowid LIMIT 1",true);
        if (!$job) break;
        if (hx_pause_batch(hx_process_one($job,$config))) return null;
    }
    return $i;
}

// Under the normal worker/admin locks, retry only an existing local binding.
// Never accept a reservation/stay association supplied by a browser.
function hx_retry_known(string $stay, array $config): void {
    if (!hx_code($stay)) throw new RuntimeException('hostex_unknown_stay');
    $q = hx_queue();
    $q->exec('BEGIN IMMEDIATE');
    try {
        hx_exec("INSERT OR IGNORE INTO jobs(stay,reservation,due)
            SELECT stay,reservation,:now FROM managed WHERE stay=:stay AND expires>:now",
            ['stay'=>$stay,'now'=>time()]);
        hx_exec("UPDATE jobs SET due=:now,attempts=0,state='pending',generation=generation+1 WHERE stay=:stay",
            ['stay'=>$stay,'now'=>time()]);
        $stmt = $q->prepare('SELECT * FROM jobs WHERE stay=:stay');
        $stmt->bindValue(':stay',$stay,SQLITE3_TEXT);
        $job = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$job) throw new RuntimeException('hostex_unknown_stay');
        $q->exec('COMMIT');
    } catch (Throwable $e) {
        $q->exec('ROLLBACK');
        throw $e;
    }
    $error = hx_process_one($job,$config);
    if ($error!==null) throw new RuntimeException($error);
}

function hx_process_one(array $job,array $config): ?string {
    $q = hx_queue();
    $key = ['stay'=>$job['stay'],'generation'=>$job['generation']];
    try {
        hx_sync_job($job,$config);
    } catch (Throwable $e) {
        hx_exec('UPDATE scan_progress SET job_error=:error',['error'=>hx_reason($e,'hostex_job')]);
        $tries = $job['attempts']+1;
        hx_exec('UPDATE jobs SET state=:state,attempts=:tries,due=:due WHERE stay=:stay AND generation=:generation',
            $key+['state'=>$tries>=6?'failed':'pending','tries'=>$tries,'due'=>time()+30*2**$tries]);
        return hx_reason($e,'hostex_job');
    }
    $q->exec('BEGIN IMMEDIATE');
    try {
        hx_exec('DELETE FROM jobs WHERE stay=:stay AND generation=:generation',$key);
        if ($q->changes()) {
            hx_exec('UPDATE scan_progress SET succeeded=succeeded+1');
            hx_exec('UPDATE scan SET last_success=:now',['now'=>time()]);
        }
        $q->exec('COMMIT');
    } catch (Throwable $e) {
        $q->exec('ROLLBACK');
        throw $e;
    }
    return null;
}