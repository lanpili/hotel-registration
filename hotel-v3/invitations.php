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

function invitation_resolve(string $token): ?array {
    if (!invitation_token_validity($token)) return null;
    $result = invitation_query("SELECT i.* FROM invitations i JOIN hotels h ON h.id=i.hotel_id
        WHERE i.token=:token AND i.status='active' AND i.expires_at>:now AND h.active=1",
        ['token'=>$token, 'now'=>time()]);
    return $result->fetchArray(SQLITE3_ASSOC) ?: null;
}

function invitation_progress(int $id): int {
    $result = invitation_query('SELECT coalesce(sum(guest_count),0) FROM bookings
        WHERE invitation_id=:id AND deleted_at IS NULL', compact('id'));
    return (int)$result->fetchArray(SQLITE3_NUM)[0];
}
