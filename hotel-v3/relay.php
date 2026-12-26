<?php
declare(strict_types=1);
require_once __DIR__.'/integration.php';
require_once __DIR__.'/hostex.php';

function relay_db(bool $create=false): ?SQLite3 {
    static $db;
    if ($db) return $db;
    $dir=hx_dir($create);
    if (!$dir || (!$create && !is_file($dir.'/relay.sqlite'))) return null;
    if (is_link($dir.'/relay.sqlite')) throw new RuntimeException('relay_storage');
    $q=new SQLite3($dir.'/relay.sqlite');
    $q->enableExceptions(true);
    $q->busyTimeout(3000);
    $q->exec("CREATE TABLE IF NOT EXISTS state(id INTEGER PRIMARY KEY,marker TEXT,token TEXT,last_received INTEGER,last_read INTEGER,delivered INTEGER DEFAULT 0);
        INSERT OR IGNORE INTO state(id) VALUES(1);
        CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY AUTOINCREMENT,digest TEXT,registration INTEGER,payload TEXT,received INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS dedup ON events(digest);
        CREATE INDEX IF NOT EXISTS snapshots ON events(registration,id);
        CREATE INDEX IF NOT EXISTS expiry ON events(received);
        CREATE INDEX IF NOT EXISTS pending ON events(id) WHERE payload IS NOT NULL");
    return $db=$q;
}

function relay_health(): array {
    $q=relay_db();
    $s=$q?->querySingle('SELECT marker,last_received,last_read,token IS NOT NULL AS has_token FROM state',true);
    return ['enabled'=>isset($s['marker']),'pending'=>$q?(int)$q->querySingle('SELECT count(*) FROM events WHERE payload IS NOT NULL AND received>'.(time()-604800)):0,
        'last_received'=>$s['last_received']??null,'last_read'=>$s['last_read']??null,'marker'=>$s['marker']??null,'has_token'=>!empty($s['has_token'])];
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
        $marker=relay_health()['marker'];
        // Revocation precedes network I/O even if the remote update fails.
        if (!$on) {
            $q->exec('BEGIN IMMEDIATE; DELETE FROM events; UPDATE state SET marker=NULL,token=NULL,last_received=NULL,last_read=NULL; COMMIT');
            if ($marker && preg_match('/^relay-[a-f0-9]{48}\.txt$/D',$marker)) @unlink(__DIR__.'/'.$marker);
        }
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
        if ($on && !$marker) {
            $marker='relay-'.bin2hex(random_bytes(24)).'.txt';
            relay_signal($marker);
            $q->exec("UPDATE state SET marker='$marker'");
        }
    } finally { fclose($lock); }
}

function relay_rotate(): string {
    $token=bin2hex(random_bytes(32));
    $q=relay_db();
    if (!$q || !$q->exec("UPDATE state SET token='".hash('sha256',$token)."' WHERE marker IS NOT NULL") || !$q->changes())
        throw new RuntimeException('relay_disabled');
    return $token;
}
function relay_signal(string $marker): void {
    if (!preg_match('/^relay-[a-f0-9]{48}\.txt$/D',$marker)) throw new RuntimeException('relay_marker');
    // Static servers often derive ETags from second-resolution mtime and size.
    $path=__DIR__.'/'.$marker;
    clearstatcache(true,$path);
    $previous=is_file($path)?filesize($path):0;
    do { $length=random_int(16,256); } while (2*$length===$previous);
    hx_write(__DIR__,$marker,bin2hex(random_bytes($length)));
    if (!chmod(__DIR__.'/'.$marker,0644)) throw new RuntimeException('relay_marker');
}

function relay_cleanup(): void {
    relay_db()?->exec('DELETE FROM events WHERE received<='.(time()-604800));
}

function relay_enqueue(array $event): void {
    $q=relay_db();
    if (!$q) return;
    $payload=json_encode($event,JSON_THROW_ON_ERROR);
    $digest=hash('sha256',$payload);
    $id=$event['invitation_id']??null;
    $q->exec('BEGIN IMMEDIATE');
    try {
        $marker=$q->querySingle('SELECT marker FROM state');
        relay_cleanup();
        // A->B->A is a change. Retain the last digest even after acknowledgement.
        $duplicate=$id ? $q->querySingle('SELECT digest FROM events WHERE registration='.(int)$id.' ORDER BY id DESC LIMIT 1')===$digest
            : $q->querySingle("SELECT 1 FROM events WHERE digest='$digest' LIMIT 1");
        if ($marker && !$duplicate) {
            $stmt=$q->prepare('INSERT INTO events(digest,registration,payload,received) VALUES(:digest,:id,:payload,:now)');
            $stmt->bindValue(':digest',$digest);
            $stmt->bindValue(':id',$id,$id===null?SQLITE3_NULL:SQLITE3_INTEGER);
            $stmt->bindValue(':payload',$payload);
            $stmt->bindValue(':now',$now=time(),SQLITE3_INTEGER);
            $stmt->execute();
            $q->exec('UPDATE state SET last_received='.$now);
        }
        $q->exec('COMMIT');
    } catch (Throwable $e) { $q->exec('ROLLBACK'); throw $e; }
    if ($marker && !$duplicate) relay_signal($marker);
}

function relay_message(array $body): void {
    if (!relay_db()?->querySingle('SELECT marker FROM state')) return;
    $event=['type'=>'message_created'];
    foreach (['message_id','conversation_id'] as $key) {
        $id=$body[$key]??null;
        if (!is_string($id) || !preg_match('/^[!-~]{1,256}$/D',$id)) throw new InvalidArgumentException();
        $event[$key]=$id;
    }
    relay_enqueue($event);
}

function relay_registration(int $invitationId): void {
    if (!empty($GLOBALS['isDemo']) || !relay_db()?->querySingle('SELECT marker FROM state')) return;
    $row=invitation_query("SELECT hotel_id,order_id,guest_count FROM invitations WHERE source='hostex' AND id=:id",
        ['id'=>$invitationId])->fetchArray(SQLITE3_ASSOC);
    if (!$row || !preg_match('/^[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}$/D',$row['order_id'])) return;
    relay_enqueue(['type'=>'registration_changed','invitation_id'=>$invitationId,'hotel_id'=>(int)$row['hotel_id'],
        'stay_code'=>$row['order_id'],'registered'=>invitation_progress($invitationId),'expected'=>(int)$row['guest_count'],
        'confirmed'=>function_exists('attendance_count') ? attendance_count($invitationId) : null]);
}
