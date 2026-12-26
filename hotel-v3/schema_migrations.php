<?php
/**
 * V3-only, forward-only SQLite schema migrations.
 * Bump APP_SCHEMA_VERSION and add every intervening step before shipping a
 * release that changes the database. Each step runs in its own transaction.
 */
function v3_schema_migrations(): array {
    return [
        2 => static function (SQLite3 $db): void {
            $db->exec("CREATE TABLE integration_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, read_names INTEGER NOT NULL DEFAULT 0, token_hash TEXT NOT NULL UNIQUE, hotel_ids TEXT NOT NULL, created_at TEXT NOT NULL, revoked_at TEXT);
CREATE TABLE integration_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE integration_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL UNIQUE, event_type TEXT NOT NULL, booking_id INTEGER NOT NULL, revision INTEGER NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL, available_at TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, lease TEXT, failed_at TEXT, locked_at TEXT, delivered_at TEXT, last_error TEXT NOT NULL DEFAULT '');
CREATE TABLE integration_revisions (booking_id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, updated_at TEXT NOT NULL, previous_hotel_id INTEGER, previous_arrival TEXT, previous_departure TEXT);
CREATE TABLE integration_changes(seq INTEGER PRIMARY KEY AUTOINCREMENT, booking_id INTEGER, ref TEXT, revision INTEGER, hotel_id INTEGER, cin TEXT, cout TEXT, stamp TEXT, deleted TEXT, old_hotel INTEGER, old_in TEXT, old_out TEXT, UNIQUE(booking_id,revision));
INSERT INTO integration_changes(booking_id,ref,revision,hotel_id,cin,cout,stamp,deleted) SELECT id,reference,1,hotel_id,substr(arrival,1,10),substr(departure,1,10),deleted_at,deleted_at FROM bookings;
CREATE INDEX change_scope ON integration_changes(hotel_id,seq);
CREATE TABLE integration_rate (bucket TEXT PRIMARY KEY, hits INTEGER NOT NULL, expires_at INTEGER NOT NULL);
CREATE INDEX integration_outbox_due ON integration_outbox(delivered_at,available_at,locked_at);
CREATE INDEX bookings_deleted_hotel_arrival ON bookings(deleted_at,hotel_id,arrival);");
        },
        3 => static function (SQLite3 $db): void {
            $db->exec("ALTER TABLE bookings ADD COLUMN submission_hash TEXT;
                CREATE TABLE admin_audit (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, occurred_at TEXT NOT NULL,
                    admin_id INTEGER NOT NULL, operator TEXT NOT NULL, action TEXT NOT NULL,
                    hotel_id INTEGER, subject INTEGER, outcome TEXT NOT NULL
                );
                CREATE INDEX audit_by_hotel ON admin_audit(hotel_id, id);
                CREATE INDEX bookings_checkout ON bookings(hotel_id,deleted_at,departure);
                CREATE INDEX outbox_created ON integration_outbox(created_at);");
        },
        // Example for a future release:
        // 2 => static function (SQLite3 $db): void {
        //     $db->exec("ALTER TABLE bookings ADD COLUMN source TEXT NOT NULL DEFAULT ''");
        // },
    ];
}

function validate_v3_migration_path(int $current, int $target, array $steps): void {
    if ($current < 1 || $target < 1 || $current > $target) {
        throw new RuntimeException('Invalid V3 schema version.');
    }
    for ($next = $current + 1; $next <= $target; $next++) {
        if (!isset($steps[$next]) || !is_callable($steps[$next])) {
            throw new RuntimeException('Missing V3 schema migration step: '.$next);
        }
    }
}

function run_v3_schema_migrations(SQLite3 $db, int $current, int $target, array $steps): void {
    validate_v3_migration_path($current, $target, $steps);
    for ($next = $current + 1; $next <= $target; $next++) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $actual = (int)$db->querySingle("SELECT value FROM app_meta WHERE key='schema_version'");
            if ($actual >= $next) {
                $db->exec('COMMIT');
                continue;
            }
            if ($actual !== $next - 1) {
                throw new RuntimeException('V3 schema version changed unexpectedly.');
            }
            $steps[$next]($db);
            $statement = $db->prepare("UPDATE app_meta SET value=:version WHERE key='schema_version'");
            $statement->bindValue(':version', (string)$next, SQLITE3_TEXT);
            if ($statement->execute() === false || $db->changes() !== 1) {
                throw new RuntimeException('Could not record V3 schema version.');
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $error;
        }
    }
}

function snapshot_before_v3_migration(SQLite3 $db, int $fromVersion): string {
    $directory = PRIVATE_DIR.'/migration-snapshots';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create V3 migration snapshot directory.');
    }
    $path = $directory.'/schema-'.$fromVersion.'-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sqlite';
    $snapshot = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
    try {
        if (!$db->backup($snapshot)) throw new RuntimeException('Could not create V3 migration snapshot.');
    } catch (Throwable $error) {
        $snapshot->close();
        if (is_file($path)) unlink($path);
        throw $error;
    }
    $snapshot->close();
    chmod($path, 0600);
    $files = glob($directory.'/schema-*.sqlite') ?: [];
    rsort($files, SORT_STRING);
    foreach (array_slice($files, 3) as $old) if (is_file($old)) unlink($old);
    return $path;
}
