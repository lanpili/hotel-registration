<?php
function invitation_token_validity(string $token): bool {
    return preg_match('/^[A-Za-z0-9_-]{16}$/D', $token) === 1;
}

// The standalone API and guest flow must use their existing transaction/connection.
function invitation_query(string $sql, array $params = []): SQLite3Result {
    global $db;
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue(':'.$key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    return $stmt->execute();
}

function invitation_checkout(string $day): int {
    return (int)strtotime($day.' 11:00:00 Asia/Tokyo');
}
function invitation_resolve(string $token, ?int $now=null): ?array {
    global $isDemo;
    $now ??= time();
    if (!invitation_token_validity($token)) return null;
    $result = invitation_query("SELECT i.* FROM invitations i JOIN hotels h ON h.id=i.hotel_id
        WHERE i.token=:token AND i.status='active' AND i.expires_at>:now AND h.active=1",
        ['token'=>$token, 'now'=>$now]);
    $row=$result->fetchArray(SQLITE3_ASSOC);
    if (!$row) return null;
    if (empty($isDemo)) $row['expires_at']=min($row['expires_at'],invitation_checkout($row['departure']));
    return $row['expires_at']>$now?$row:null;
}

function invitation_progress(int $id): int {
    $result = invitation_query('SELECT coalesce(sum(guest_count),0) FROM bookings
        WHERE invitation_id=:id AND deleted_at IS NULL', compact('id'));
    return (int)$result->fetchArray(SQLITE3_NUM)[0];
}
// Connection-local triggers never enter archives. Coalesce changes in the same
// transaction as the booking; the worker alone decides whether to write back.
function invitation_watch_changes(SQLite3 $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS hostex_dirty(invitation_id INTEGER PRIMARY KEY,generation INTEGER NOT NULL)');
    // This connection-local signal rolls back alongside the durable outbox.
    $db->exec('CREATE TEMP TABLE hx_changed(id INTEGER PRIMARY KEY)');
    $invalidate='';
    if (is_file(__DIR__.'/attendance.php') && $db->querySingle("SELECT 1 FROM sqlite_master WHERE name='attendance_log'")) {
        require_once __DIR__.'/attendance.php';
        attendance_watch($db);
        $invalidate="INSERT INTO attendance_log(invitation_id,hotel_id,stay_code,action,actor,reason,expected,occurred_at)
            SELECT id,hotel_id,order_id,'invalidate','system','registration',guest_count,strftime('%s','now')
            FROM invitations WHERE id=ROW_ID AND source='hostex';";
    }
    register_shutdown_function(static function () use ($db) {
        try {
            if (!$db->querySingle('SELECT 1 FROM hx_changed LIMIT 1')) return;
            // BEGIN fails if an open transaction never committed. Do not publish it.
            if (!$db->exec('BEGIN')) return;
            $db->exec('COMMIT');
            if (PHP_SAPI!=='cli') {
                ignore_user_abort(true);
                if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                else { while (ob_get_level() && @ob_end_flush()) {} flush(); }
            }
            if (is_file(__DIR__.'/relay.php')) {
                if (is_file(__DIR__.'/attendance.php')) require_once __DIR__.'/attendance.php';
                require_once __DIR__.'/relay.php';
                $changes=$db->query('SELECT id FROM hx_changed');
                while ($row=$changes->fetchArray(SQLITE3_NUM)) {
                    try { relay_registration((int)$row[0]); } catch (Throwable) { /* Independent of Hostex. */ }
                }
            }
            if (PHP_SAPI==='cli') return;
            require_once __DIR__.'/integration.php';
            require_once __DIR__.'/hostex.php';
            require_once __DIR__.'/hostex_sync.php';
            if (hx_progress_enabled(hx_config())) hx_run(2,false,false,true);
        } catch (Throwable) { /* CLI retries the durable Hostex handoff or job. */ }
    });
    foreach ([
        ['added','INSERT','NEW','1'],
        ['removed','DELETE','OLD','1'],
        ['edited','UPDATE','NEW','OLD.guest_count IS NOT NEW.guest_count OR OLD.deleted_at IS NOT NEW.deleted_at OR OLD.invitation_id IS NOT NEW.invitation_id'],
        ['unlinked','UPDATE','OLD','OLD.invitation_id IS NOT NEW.invitation_id'],
    ] as [$name,$event,$row,$condition]) {
        $record=str_replace('ROW_ID',"{$row}.invitation_id",$invalidate);
        $db->exec("CREATE TEMP TRIGGER hx_{$name} AFTER {$event} ON main.bookings
            WHEN {$row}.invitation_id IS NOT NULL AND ($condition)
            BEGIN
                $record
                INSERT OR IGNORE INTO hx_changed SELECT id FROM invitations
                    WHERE id={$row}.invitation_id AND source='hostex';
                INSERT INTO hostex_dirty(invitation_id,generation)
                SELECT id,1 FROM invitations WHERE id={$row}.invitation_id AND source='hostex'
                ON CONFLICT(invitation_id) DO UPDATE SET generation=generation+1;
            END");
    }
}
