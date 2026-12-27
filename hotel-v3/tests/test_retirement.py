import pathlib
import shutil
import sqlite3
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class Retirement(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.site = pathlib.Path(tmp.name)

    def test_obsolete_ota_files_do_nothing_even_without_app(self):
        for name in ('integration_worker.php', 'delivery.php'):
            shutil.copy(ROOT / name, self.site)
            result = subprocess.run(['php', name], cwd=self.site, capture_output=True)
            self.assertEqual((result.returncode, result.stdout, result.stderr), (0, b'', b''))
        self.assertFalse((self.site / 'private').exists())

    def php(self, code):
        subprocess.run(['php', '-r', "ini_set('session.save_path',getcwd()); require 'app.php'; require_once 'integration.php'; " + code],
                       cwd=self.site, check=True)

    def test_upgrade_preserves_invitation_credentials_and_removes_delivery(self):
        for src in ROOT.glob('*.php'):
            shutil.copy(src, self.site)
        self.php('')
        db = sqlite3.connect(self.site / 'private/hotel.sqlite')
        self.addCleanup(db.close)
        db.executescript("""
            DROP TABLE party_files; DROP TABLE party_history; DROP TABLE party_forms; DROP INDEX guests_name_booking; DROP INDEX bookings_hotel_period; ALTER TABLE invitations DROP COLUMN party_mode;
            UPDATE app_meta SET value='4' WHERE key='schema_version';
            DROP TABLE IF EXISTS integration_outbox;
            CREATE TABLE integration_outbox(payload TEXT);
            INSERT INTO integration_outbox VALUES('pending');
            CREATE TABLE IF NOT EXISTS integration_settings(key TEXT PRIMARY KEY,value TEXT);
            CREATE TABLE IF NOT EXISTS integration_revisions(booking_id INTEGER PRIMARY KEY);
            INSERT INTO integration_settings VALUES('cron_status','running');
            INSERT INTO settings VALUES('integration_webhook','1'),('integration_webhook_url','https://receiver.invalid'),
              ('integration_retention','30'),('integration_api','1');
            INSERT INTO integration_tokens(token_hash,hotel_ids,created_at) VALUES('test','[1]','now');
            INSERT INTO integration_rate VALUES('1',2,9999999999);
            INSERT INTO integration_changes(booking_id,revision,ref) VALUES(1,1,'abc');
            INSERT INTO hostex_dirty VALUES(42,1);
        """)
        self.php("if(function_exists('integration_queue') || function_exists('integration_secret') || function_exists('integration_save_secret'))exit(1);")
        self.assertEqual(db.execute("SELECT key,value FROM settings WHERE key LIKE 'integration_%'").fetchall(), [('integration_api','1')])
        self.assertEqual(db.execute("SELECT name FROM sqlite_master WHERE name IN ('integration_outbox','integration_settings','integration_revisions')").fetchall(), [])
        self.assertEqual(db.execute('SELECT token_hash FROM integration_tokens').fetchone(), ('test',))
        self.assertEqual(db.execute('SELECT hits FROM integration_rate').fetchone(), (2,))
        self.assertEqual(db.execute('SELECT ref FROM integration_changes').fetchone(), ('abc',))
        self.assertEqual(db.execute('SELECT invitation_id FROM hostex_dirty').fetchone(), (42,))

    def test_submit_has_no_post_commit_delivery(self):
        source = (ROOT / 'submit.php').read_text()
        self.assertIn('integration_emit(', source)
        self.assertNotIn('delivery_', source)
        self.assertNotIn('delivery.php', source)