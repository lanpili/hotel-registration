<?php
declare(strict_types=1);

function relay_feed_active(string $name): bool {
    return (bool)preg_match('/^events-[a-f0-9]{48}\.txt$/D',$name);
}

function relay_feed_remove(string $name): void {
    if (preg_match('/^relay-([a-f0-9]{48})\.txt$/D',$name,$m)) {
        relay_unlink('events-'.$m[1].'.txt');
    } elseif (!relay_feed_active($name)) throw new RuntimeException('relay_marker');
    relay_unlink($name);
}

function relay_unlink(string $name): void {
    $path=__DIR__.'/'.$name;
    clearstatcache(true,$path);
    if ((is_link($path) || file_exists($path)) && !@unlink($path)) throw new RuntimeException('relay_remove');
}

function relay_feed_publish(string $name,string $bytes): void {
    $path=__DIR__.'/'.$name;
    if (!is_link($path) && is_file($path)) {
        $size=filesize($path);
        if (($size===strlen($bytes) || $size===strlen($bytes)+1) && (fileperms($path)&0777)===0644) {
            $old=@file_get_contents($path,false,null,0,$size+1);
            if ($old===$bytes || $old===$bytes."\n") return;
        }
        // Distinguish adjacent writes with second-resolution size/mtime ETags.
        if ($size===strlen($bytes)) $bytes.="\n";
    }
    $tmp=__DIR__.'/.feed-'.bin2hex(random_bytes(16));
    $fp=@fopen($tmp,'xb');
    if (!$fp) throw new RuntimeException('relay_write');
    try {
        if (fwrite($fp,$bytes)!==strlen($bytes) || !fflush($fp) || !chmod($tmp,0644) || !rename($tmp,__DIR__.'/'.$name))
            throw new RuntimeException('relay_write');
    } finally { fclose($fp); @unlink($tmp); }
}

// A legacy switch alone never authorizes the worker to publish.
function relay_legacy_granted(): bool {
    $path=integration_secret_dir().'/bot-v1.json';
    if (is_link($path) || !is_file($path)) return false;
    $grant=json_decode((string)@file_get_contents($path,false,null,0,4096),true,8);
    return is_array($grant['scopes']??null) && in_array('relay',$grant['scopes'],true)
        && is_string($grant['hash']??null) && preg_match('/^[a-f0-9]{64}$/D',$grant['hash']);
}

function relay_retire_grant(): void {
    $dir=integration_secret_dir();
    $paths=[$dir.'/bot-v1.json'];
    if (!is_link($dir.'/key-display')) $paths[]=$dir.'/key-display/bot-1';
    foreach ($paths as $path) {
        if ((is_file($path) || is_link($path)) && !@unlink($path)) error_log('Legacy grant cleanup failed.');
    }
}

function relay_feed_refresh(bool $migrate=false): void {
    $q=relay_db();
    $marker=(string)$q?->querySingle('SELECT marker FROM state');
    if ($marker==='') return;
    if (!$migrate || relay_feed_active($marker)) {
        relay_feed_update($q,'refresh');
        return;
    }
    // Keep account changes out of the verification window, without holding SQLite across HTTP.
    $lock=fopen(hx_dir(true).'/admin.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
    try {
        $verified=false;
        if (relay_accepts($marker)) {
            $c=hx_config();
            if (!empty($c['enabled']) && !empty($c['webhook_id']) && !empty($c['secret'])) {
                try { $verified=in_array('message_created',relay_subscriptions($c),true); }
                catch (RuntimeException $e) { if ($e->getMessage()!=='hostex_webhook') throw $e; }
            }
        }
        relay_feed_update($q,$verified?'worker':'cleanup');
    } finally { fclose($lock); }
}

function relay_rotate_url(): void {
    $q=relay_db();
    if (!$q) throw new RuntimeException('relay_disabled');
    relay_feed_update($q,'rotate');
}

// Serialize URL changes, revocation and publication under the same SQLite write lock.
function relay_feed_update(SQLite3 $q,string $action): void {
    $q->exec('BEGIN IMMEDIATE');
    try {
        clearstatcache();
        $name=(string)$q->querySingle('SELECT marker FROM state');
        if ($action==='disable') {
            if ($name!=='') relay_feed_remove($name);
            $q->exec('DELETE FROM events; UPDATE feed_window SET floor=0; UPDATE state SET marker=NULL,last_received=NULL; COMMIT');
            relay_retire_grant();
            return;
        }
        if ($action==='rotate' && !relay_feed_active($name)) throw new RuntimeException('relay_disabled');
        if ($action==='rotate' || !relay_feed_active($name)) {
            if ($action==='refresh' || ($action==='worker' && $name==='')) { $q->exec('ROLLBACK'); return; }
            if ($name!=='') relay_feed_remove($name);
            if ($action==='cleanup' || ($action==='worker' && !relay_legacy_granted())) { $q->exec('ROLLBACK'); return; }
            $fresh=true;
            $name='events-'.bin2hex(random_bytes(24)).'.txt';
            $q->exec("UPDATE state SET marker='$name'");
        }
        relay_trim($q);
        $floor=(int)$q->querySingle('SELECT floor FROM feed_window');
        $rows=$q->query('SELECT id,payload,received FROM events ORDER BY id DESC LIMIT 100');
        $events=[];
        while ($row=$rows->fetchArray(SQLITE3_ASSOC)) {
            $event=relay_event(json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR));
            $ids=$event['type']==='message_created'
                ? ['conversation_id'=>$event['conversation_id'],'message_id'=>$event['message_id']]
                : array_intersect_key($event,array_flip(['stay_code','reservation_code','property_id','status']));
            $events[]=['id'=>$row['id'],'type'=>$event['type']]+$ids+['timestamp'=>$row['received']];
        }
        $rows->finalize();
        $high=$events[0]['id']??$floor;
        $frame=['v'=>1,'floor'=>$floor,'high'=>$high,'events'=>array_reverse($events)];
        relay_feed_publish($name,json_encode($frame,JSON_THROW_ON_ERROR));
        $published=true;
        $q->exec('COMMIT');
    } catch (Throwable $e) {
        $q->exec('ROLLBACK');
        if (isset($fresh) && isset($published)) relay_feed_remove($name);
        throw $e;
    }
    if (isset($fresh)) relay_retire_grant();
}

// The worker retries publication from committed event history.
function relay_feed_retry(): void {
    try { relay_feed_refresh(); }
    catch (Throwable) { error_log('Relay feed refresh unavailable.'); }
}