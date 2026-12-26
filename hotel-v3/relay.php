<?php
declare(strict_types=1);
require_once __DIR__.'/integration.php';
require_once __DIR__.'/hostex.php';
require_once __DIR__.'/relay_feed.php';

function relay_db(bool $create=false): ?SQLite3 {
    static $db;
    if ($db) return $db;
    $dir=hx_dir($create);
    if (!$dir || (!$create && !is_file($dir.'/relay.sqlite'))) return null;
    if (is_link($dir.'/relay.sqlite')) throw new RuntimeException('relay_storage');
    $q=new SQLite3($dir.'/relay.sqlite');
    $q->enableExceptions(true);
    $q->busyTimeout(3000);
    $q->exec("CREATE TABLE IF NOT EXISTS state(id INTEGER PRIMARY KEY,marker TEXT,last_received INTEGER);
        INSERT OR IGNORE INTO state(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY AUTOINCREMENT,digest TEXT,registration INTEGER,payload TEXT,received INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS dedup ON events(digest);
        CREATE INDEX IF NOT EXISTS snapshots ON events(registration,id);
        CREATE TABLE IF NOT EXISTS feed_window(id INTEGER PRIMARY KEY,floor INTEGER NOT NULL);
        INSERT OR IGNORE INTO feed_window VALUES(1,0)");
    return $db=$q;
}

function relay_health(): array {
    $s=relay_db()?->querySingle('SELECT marker,last_received FROM state',true);
    $marker=$s['marker']??'';
    $on=relay_feed_active($marker);
    return ['enabled'=>$on,'migration_pending'=>!$on && relay_accepts($marker),
        'marker'=>$on?$marker:null,'last_received'=>$s['last_received']??null];
}

function relay_subscriptions(array $c): array {
    $hooks=hx_api('GET','webhooks')['webhooks']??[];
    foreach ($hooks as $hook) {
        if (($hook['id']??null)!==$c['webhook_id']) continue;
        $events=$hook['events']??null;
        if (($hook['manageable']??null)!==true || ($hook['url']??null)!==$c['base_url'].'hostex_webhook.php'
            || !is_array($events) || !array_is_list($events) || array_filter($events,'is_string')!==$events
            || array_diff(['reservation_created','reservation_updated','reservation_cancelled'],$events)) break;
        return $events;
    }
    throw new RuntimeException('hostex_webhook');
}

function relay_set_enabled(bool $on): void {
    $lock=fopen(hx_dir(true).'/admin.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('hostex_busy');
    try {
        $q=relay_db(true);
        // Revoke before network I/O even if remote changes fail.
        if (!$on) relay_feed_update($q,'disable');
        $c=hx_config();
        if (!$c['enabled'] || !$c['webhook_id'] || !$c['secret']) {
            if (!$on) return;
            throw new RuntimeException('hostex_disabled');
        }
        $before=relay_subscriptions($c);
        $events=array_values(array_diff($before,['message_created']));
        if ($on) $events[]='message_created';
        if (count($events)!==count($before)) {
            hx_api('PATCH','webhooks/'.$c['webhook_id'],compact('events'));
            $after=relay_subscriptions($c);
            sort($after);sort($events);
            if ($events!==$after) throw new RuntimeException('hostex_webhook');
        }
        if ($on) relay_feed_update($q,'enable');
    } finally { fclose($lock); }
}

// Caller holds a write transaction. Old installations can have gaps in IDs.
function relay_trim(SQLite3 $q): void {
    $q->exec('DELETE FROM events WHERE payload IS NULL');
    $cutoff=time()-7*86400;
    $expired=(int)$q->querySingle("SELECT max(id) FROM events WHERE received<$cutoff");
    $omitted=(int)$q->querySingle('SELECT id FROM events ORDER BY id DESC LIMIT 1 OFFSET 100');
    $omitted=max($expired,$omitted);
    if ($omitted) $q->exec("UPDATE feed_window SET floor=max(floor,$omitted); DELETE FROM events WHERE id<=$omitted");
}

// Private registration counts distinguish successive progress changes.
function relay_event(array $event): array {
    if ($event['type']==='message_created') {
        foreach (['conversation_id','message_id'] as $key) {
            if (!is_string($event[$key]??null) || !preg_match('/^[!-~]{1,256}$/D',$event[$key])) throw new InvalidArgumentException();
        }
        return ['type'=>'message_created','message_id'=>$event['message_id'],'conversation_id'=>$event['conversation_id']];
    }
    if ($event['type']!=='registration_changed' || !is_string($event['stay_code']??null)
        || !preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D',$event['stay_code'])) throw new InvalidArgumentException();
    $result=['type'=>'registration_changed','stay_code'=>$event['stay_code']];
    $status=$event['status']??null;
    if (isset($event['registered'],$event['expected'])) {
        $n=(int)$event['registered'];
        $expected=(int)$event['expected'];
        $result+=['invitation_id'=>(int)($event['invitation_id']??0),'hotel_id'=>(int)($event['hotel_id']??0),
            'registered'=>$n,'expected'=>$expected];
        $status=$n===0?'pending':($n===$expected?'complete':'partial');
    }
    $code=$event['reservation_code']??null;
    $property=$event['property_id']??null;
    if (is_string($code) && preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D',$code)
        && is_int($property) && $property>0 && in_array($status,['pending','partial','complete'],true)) {
        $result+=['reservation_code'=>$code,'property_id'=>$property,'status'=>$status];
    }
    return $result;
}

function relay_enqueue(array $event): void {
    $q=relay_db();
    if (!$q) return;
    $event=relay_event($event);
    $payload=json_encode($event,JSON_THROW_ON_ERROR);
    $digest=hash('sha256',$payload);
    $id=$event['invitation_id']??null;
    $q->exec('BEGIN IMMEDIATE');
    try {
        $marker=$q->querySingle('SELECT marker FROM state');
        relay_trim($q);
        // A->B->A is a change; compare against only the latest registration snapshot.
        if ($id) {
            $previous=$q->querySingle('SELECT payload FROM events WHERE registration='.(int)$id.' AND payload IS NOT NULL ORDER BY id DESC LIMIT 1');
            $duplicate=$previous && relay_event(json_decode($previous,true,8,JSON_THROW_ON_ERROR))===$event;
        } else {
            $duplicate=$q->querySingle("SELECT 1 FROM events WHERE digest='$digest' AND payload IS NOT NULL LIMIT 1");
        }
        if (relay_accepts((string)$marker) && !$duplicate) {
            $stmt=$q->prepare('INSERT INTO events(digest,registration,payload,received) VALUES(:digest,:id,:payload,:now)');
            $stmt->bindValue(':digest',$digest);
            $stmt->bindValue(':id',$id,$id===null?SQLITE3_NULL:SQLITE3_INTEGER);
            $stmt->bindValue(':payload',$payload);
            $stmt->bindValue(':now',$now=time(),SQLITE3_INTEGER);
            $stmt->execute();
            relay_trim($q);
            $q->exec('UPDATE state SET last_received='.$now);
        }
        $q->exec('COMMIT');
    } catch (Throwable $e) { $q->exec('ROLLBACK'); throw $e; }
    if ($marker && !$duplicate) relay_feed_retry();
}

// Keep collecting while an authorized upgrade waits for its first worker tick.
function relay_accepts(?string $marker=null): bool {
    $marker??=(string)relay_db()?->querySingle('SELECT marker FROM state');
    return relay_feed_active($marker) || (preg_match('/^relay-[a-f0-9]{48}\.txt$/D',$marker) && relay_legacy_granted());
}

function relay_message(array $body): void {
    if (!relay_accepts()) return;
    relay_enqueue(['type'=>'message_created']+$body);
}

function relay_registration(int $invitationId): void {
    if (!empty($GLOBALS['isDemo']) || !relay_accepts()) return;
    $row=invitation_query("SELECT hotel_id,order_id,guest_count FROM invitations WHERE source='hostex' AND id=:id",
        ['id'=>$invitationId])->fetchArray(SQLITE3_ASSOC);
    if (!$row || !preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D',$row['order_id'])) return;
    $identity=null;
    if (is_file(__DIR__.'/relay_identity.php')) {
        require_once __DIR__.'/relay_identity.php';
        try { $identity=relay_stay_identity($row['order_id']); }
        catch (Throwable) { error_log('Relay identity unavailable.'); }
    }
    relay_enqueue(['type'=>'registration_changed','invitation_id'=>$invitationId,'hotel_id'=>(int)$row['hotel_id'],
        'stay_code'=>$row['order_id'],'registered'=>invitation_progress($invitationId),'expected'=>(int)$row['guest_count']]+($identity??[]));
}