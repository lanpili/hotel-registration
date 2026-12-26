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
        CREATE TABLE IF NOT EXISTS relay_cursor(id INTEGER PRIMARY KEY,epoch TEXT NOT NULL,delivered INTEGER NOT NULL);
        INSERT OR IGNORE INTO relay_cursor VALUES(1,hex(randomblob(16)),0);
        CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY AUTOINCREMENT,digest TEXT,registration INTEGER,payload TEXT,received INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS dedup ON events(digest);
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
    // Retire only obsolete rows. The floor signals a gap, not a deletion boundary.
    $rows=$q->query('SELECT id,payload FROM events');
    $retired=[];
    while ($row=$rows->fetchArray(SQLITE3_ASSOC)) {
        if ((json_decode($row['payload'],true,8)['type']??null)==='registration_changed') $retired[]=(int)$row['id'];
    }
    $rows->finalize();
    if ($retired) {
        $q->exec('UPDATE feed_window SET floor=max(floor,'.max($retired).'); DELETE FROM events WHERE id IN ('.implode(',',$retired).')');
    }
    $cutoff=time()-7*86400;
    $expired=(int)$q->querySingle("SELECT max(id) FROM events WHERE received<$cutoff");
    $omitted=(int)$q->querySingle('SELECT id FROM events ORDER BY id DESC LIMIT 1 OFFSET 100');
    $omitted=max($expired,$omitted);
    if ($omitted) $q->exec("UPDATE feed_window SET floor=max(floor,$omitted); DELETE FROM events WHERE id<=$omitted");
}

function relay_event(array $event): array {
    if (($event['type']??null)==='message_created') {
        foreach (['conversation_id','message_id'] as $key) {
            if (!is_string($event[$key]??null) || !preg_match('/^[!-~]{1,256}$/D',$event[$key])) throw new InvalidArgumentException();
        }
        return ['type'=>'message_created','message_id'=>$event['message_id'],'conversation_id'=>$event['conversation_id']];
    }
    require_once __DIR__.'/hostex_sync.php';
    if (($event['type']??null)!=='reservation_updated' || !hx_code($event['reservation_code']??null)
        || !hx_code($event['stay_code']??null)) throw new InvalidArgumentException();
    return ['type'=>'reservation_updated','reservation_code'=>$event['reservation_code'],'stay_code'=>$event['stay_code']];
}

// Rotation and legacy migration preserve consent; disable starts a new epoch.
function relay_scope(array $config): ?string {
    $state=relay_db()?->querySingle('SELECT marker,epoch FROM state CROSS JOIN relay_cursor',true);
    if (!$state || empty($config['enabled']) || !relay_accepts((string)$state['marker'])) return null;
    return hash('sha256',json_encode([$state['epoch'],$config['token'],$config['webhook_id']??0],JSON_THROW_ON_ERROR));
}

function relay_drain(int $limit): void {
    // Always take the oldest row. Never advance past a failed insert.
    while ($limit-- > 0 && ($row=hx_queue()->querySingle('SELECT * FROM reservation_outbox ORDER BY id LIMIT 1',true))) {
        relay_enqueue(['type'=>'reservation_updated','reservation_code'=>$row['reservation'],
            'stay_code'=>$row['stay']],$row);
        hx_exec('DELETE FROM reservation_outbox WHERE id=:id',['id'=>$row['id']]);
    }
}

function relay_enqueue(array $event, ?array $delivery=null): void {
    $q=relay_db();
    if (!$q) return;
    $event=relay_event($event);
    $payload=json_encode($event,JSON_THROW_ON_ERROR);
    // hx_receive deduplicates updates by delivery ID, not by reservation/stay.
    $digest=$event['type']==='message_created' ? hash('sha256',$payload) : null;
    $q->exec('BEGIN IMMEDIATE');
    try {
        $marker=$q->querySingle('SELECT marker FROM state');
        if ($delivery!==null) {
            // Commit the cursor with the event, independent of feed trimming. A crash
            // before outbox deletion or a concurrent drain can safely retry this ID.
            $id=(int)$delivery['id'];
            if ($delivery['scope']!==relay_scope(hx_config()) || $id<=$q->querySingle('SELECT delivered FROM relay_cursor')) {
                $q->exec('ROLLBACK');
                return;
            }
            $q->exec("UPDATE relay_cursor SET delivered=$id");
        }
        relay_trim($q);
        $duplicate=$digest!==null && $q->querySingle("SELECT 1 FROM events WHERE digest='$digest' AND payload IS NOT NULL LIMIT 1");
        if (relay_accepts((string)$marker) && !$duplicate) {
            $stmt=$q->prepare('INSERT INTO events(digest,payload,received) VALUES(:digest,:payload,:now)');
            $stmt->bindValue(':digest',$digest);
            $stmt->bindValue(':payload',$payload);
            $stmt->bindValue(':now',$now=time(),SQLITE3_INTEGER);
            $stmt->execute();
            if (!$q->changes()) throw new RuntimeException('relay_insert');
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
