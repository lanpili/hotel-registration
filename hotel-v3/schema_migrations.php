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
CREATE TABLE integration_revisions (booking_id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, updated_at TEXT NOT NULL, previous_hotel_id INTEGER, previous_arrival TEXT, previous_departure TEXT);
CREATE TABLE integration_changes(seq INTEGER PRIMARY KEY AUTOINCREMENT, booking_id INTEGER, ref TEXT, revision INTEGER, hotel_id INTEGER, cin TEXT, cout TEXT, stamp TEXT, deleted TEXT, old_hotel INTEGER, old_in TEXT, old_out TEXT, UNIQUE(booking_id,revision));
INSERT INTO integration_changes(booking_id,ref,revision,hotel_id,cin,cout,stamp,deleted) SELECT id,reference,1,hotel_id,substr(arrival,1,10),substr(departure,1,10),deleted_at,deleted_at FROM bookings;
CREATE INDEX change_scope ON integration_changes(hotel_id,seq);
CREATE TABLE integration_rate (bucket TEXT PRIMARY KEY, hits INTEGER NOT NULL, expires_at INTEGER NOT NULL);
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
                CREATE INDEX bookings_checkout ON bookings(hotel_id,deleted_at,departure);");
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

            // Append corrections for incremental readers without changing previous revisions.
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
        5 => static function (SQLite3 $db): void {
            // Also runs on staged legacy backups before table validation and restore.
            $db->exec("DROP TABLE IF EXISTS integration_outbox;
                DROP TABLE IF EXISTS integration_settings;
                DROP TABLE IF EXISTS integration_revisions;
                DELETE FROM settings WHERE key IN ('integration_webhook','integration_webhook_url',
                    'integration_retention','integration_secret');");
        },
        6 => static function (SQLite3 $db): void {
            // Existing submissions stay in split mode. Never consolidate historical guests by name.
            $db->exec("ALTER TABLE invitations ADD COLUMN party_mode INTEGER NOT NULL DEFAULT 0 CHECK(party_mode IN (0,1));
                UPDATE invitations SET party_mode=1,revision=revision+1
                WHERE source='hostex' AND status='active' AND guest_count<=10
                  AND NOT EXISTS(SELECT 1 FROM bookings b WHERE b.invitation_id=invitations.id);
                CREATE TABLE party_forms (
                    invitation_id INTEGER PRIMARY KEY REFERENCES invitations(id),
                    booking_id INTEGER UNIQUE REFERENCES bookings(id) ON DELETE CASCADE,
                    reference TEXT NOT NULL UNIQUE, version INTEGER NOT NULL DEFAULT 0,
                    locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0,1)),
                    submitted_total INTEGER NOT NULL DEFAULT 0, draft TEXT NOT NULL DEFAULT '',
                    updated_at TEXT NOT NULL, CHECK(locked=0 OR booking_id IS NOT NULL)
                );
                CREATE TABLE party_files (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    invitation_id INTEGER NOT NULL REFERENCES party_forms(invitation_id) ON DELETE CASCADE,
                    slot INTEGER NOT NULL CHECK(slot BETWEEN 0 AND 9), stored_name TEXT NOT NULL UNIQUE,
                    original_name TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL
                );
                CREATE INDEX party_by_slot ON party_files(invitation_id,slot);
                CREATE TABLE party_history (
                    invitation_id INTEGER NOT NULL REFERENCES party_forms(invitation_id) ON DELETE CASCADE,
                    version INTEGER NOT NULL, action TEXT NOT NULL, created_at TEXT NOT NULL,
                    request_id TEXT, fingerprint TEXT, snapshot TEXT NOT NULL,
                    PRIMARY KEY(invitation_id,version)
                );
                CREATE INDEX bookings_hotel_period ON bookings(hotel_id,deleted_at,arrival,departure);
                CREATE INDEX guests_name_booking ON guests(lower(trim(name)),booking_id);");
        },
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