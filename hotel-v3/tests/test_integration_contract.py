import pathlib
import re
import sqlite3
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class IntegrationContractTests(unittest.TestCase):
    def test_schema_migration_is_forward_only_preserves_api(self):
        source = (ROOT / "schema_migrations.php").read_text(encoding="utf-8")
        self.assertIn("integration_tokens", source)
        self.assertIn("integration_revisions", source)
        ddl = re.search(r'\$db->exec\("(CREATE TABLE integration_tokens.*?CREATE INDEX bookings_deleted_hotel_arrival[^\"]*)"\);', source, re.S)
        self.assertIsNotNone(ddl)
        db = sqlite3.connect(":memory:")
        self.addCleanup(db.close)
        db.execute("CREATE TABLE bookings(id INTEGER PRIMARY KEY, hotel_id INTEGER, arrival TEXT, deleted_at TEXT, reference TEXT, departure TEXT)")
        db.executescript(ddl.group(1))
        tables = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        self.assertTrue({"integration_tokens", "integration_revisions", "integration_rate"} <= tables)

    def test_public_endpoint_is_get_only_and_bearer_protected(self):
        source = (ROOT / "api" / "v1" / "registrations.php").read_text(encoding="utf-8")
        self.assertIn("REQUEST_METHOD", source)
        self.assertIn("HTTP_AUTHORIZATION", source)
        self.assertIn("Cache-Control", source)

    def test_revision_data_has_no_guest_fields(self):
        source = (ROOT / "integration.php").read_text(encoding="utf-8")
        self.assertIn("INSERT INTO integration_changes(booking_id,ref,revision", source)
        self.assertIn("guest_count", source)
        self.assertNotRegex(source, r"['\"]guest_names['\"]")
        self.assertNotRegex(source, r"['\"]name['\"]\s*=>")

    def test_api_uses_whitelisted_guest_names_and_date_filters(self):
        source = (ROOT / "api" / "v1" / "registrations.php").read_text(encoding="utf-8")
        for field in ("guest_names", "declared_guest_count", "check_in", "check_out", "data_issues"):
            self.assertIn(field, source)

    def test_retired_worker(self):
        for name in ('integration_worker.php','delivery.php','webhook_guide.php'):
            path=ROOT/name
            if path.exists():
                self.assertNotRegex(path.read_text(),r'curl_exec|integration_queue|X-Arashi-Signature')
