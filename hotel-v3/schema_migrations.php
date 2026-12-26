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
        4 => static function (SQLite3 $db): void {
            $db->exec("CREATE TABLE invitations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                hotel_id INTEGER NOT NULL REFERENCES hotels(id) ON DELETE CASCADE,
                source TEXT NOT NULL, order_id TEXT NOT NULL,
                token TEXT NOT NULL UNIQUE, arrival TEXT NOT NULL, departure TEXT NOT NULL,
                guest_count INTEGER NOT NULL CHECK(guest_count>0),
                status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','cancelled')),
                revision INTEGER NOT NULL DEFAULT 1, expires_at INTEGER NOT NULL,
                UNIQUE(hotel_id,source,order_id)
            );
            ALTER TABLE bookings ADD COLUMN invitation_id INTEGER REFERENCES invitations(id);
            CREATE INDEX bookings_invitation ON bookings(invitation_id,deleted_at);");

            // Append corrections for incremental readers without replaying the outbox.
            require_once __DIR__.'/roster.php';
            $db->createFunction('migration_stay',static function($index,$arrival,$departure,$actual_arrival,$actual_departure){
                return substr(roster_period(compact('arrival','departure','actual_arrival','actual_departure'))[$index],0,10);
            },5,SQLITE3_DETERMINISTIC);
            $stmt = $db->prepare("WITH current_dates AS (
                SELECT id, migration_stay(0,arrival,departure,actual_arrival,actual_departure) AS cin,
                       migration_stay(1,arrival,departure,actual_arrival,actual_departure) AS cout
                FROM bookings WHERE deleted_at IS NULL
            ) INSERT INTO integration_changes(booking_id,ref,revision,hotel_id,cin,cout,stamp,old_hotel,old_in,old_out)
            SELECT c.booking_id,c.ref,c.revision+1,c.hotel_id,d.cin,d.cout,:stamp,c.hotel_id,c.cin,c.cout
            FROM current_dates d JOIN integration_changes c ON c.booking_id=d.id
            WHERE c.revision=(SELECT max(revision) FROM integration_changes WHERE booking_id=d.id)
              AND c.deleted IS NULL AND (d.cin<>c.cin OR d.cout<>c.cout)");
            $stmt->bindValue(':stamp', date('c'), SQLITE3_TEXT);
            $stmt->execute();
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
