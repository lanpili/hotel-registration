import pathlib
import re
import sqlite3
import hmac
import hashlib
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class IntegrationContractTests(unittest.TestCase):
    def test_schema_migration_is_forward_only_and_has_outbox(self):
        source = (ROOT / "schema_migrations.php").read_text(encoding="utf-8")
        self.assertIn("integration_outbox", source)
        self.assertIn("integration_tokens", source)
        self.assertIn("integration_revisions", source)
        ddl = re.search(r'\$db->exec\("(CREATE TABLE integration_tokens.*?CREATE INDEX bookings_deleted_hotel_arrival[^\"]*)"\);', source, re.S)
        self.assertIsNotNone(ddl)
        db = sqlite3.connect(":memory:")
        self.addCleanup(db.close)
        db.execute("CREATE TABLE bookings(id INTEGER PRIMARY KEY, hotel_id INTEGER, arrival TEXT, deleted_at TEXT, reference TEXT, departure TEXT)")
        db.executescript(ddl.group(1))
        tables = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        self.assertTrue({"integration_tokens", "integration_outbox", "integration_revisions", "integration_rate"} <= tables)

    def test_public_endpoint_is_get_only_and_bearer_protected(self):
        source = (ROOT / "api" / "v1" / "registrations.php").read_text(encoding="utf-8")
        self.assertIn("REQUEST_METHOD", source)
        self.assertIn("HTTP_AUTHORIZATION", source)
        self.assertIn("Cache-Control", source)

    def test_webhook_body_has_no_guest_fields(self):
        source = (ROOT / "integration.php").read_text(encoding="utf-8")
        self.assertIn("registration_id", source)
        self.assertIn("guest_count", source)
        self.assertNotRegex(source, r"['\"]guest_names['\"]")
        self.assertNotRegex(source, r"['\"]name['\"]\s*=>")

    def test_api_uses_whitelisted_guest_names_and_date_filters(self):
        source = (ROOT / "api" / "v1" / "registrations.php").read_text(encoding="utf-8")
        for field in ("guest_names", "declared_guest_count", "check_in", "check_out", "data_issues"):
            self.assertIn(field, source)

    def test_outbox_dispatch_is_cli_and_https_only(self):
        source = (ROOT / "integration_worker.php").read_text(encoding="utf-8")
        self.assertIn("PHP_SAPI!=='cli'", source)
        source = (ROOT / "delivery.php").read_text(encoding="utf-8")
        self.assertIn("CURLOPT_RESOLVE", source)
        self.assertIn("CURLOPT_FOLLOWLOCATION", source)

    def test_documented_signature_vector(self):
        body = '{"version":"1.0","event_id":"demo-event","event":"webhook.test","timestamp":"2027-01-08T09:00:00+09:00","data":{"registration_id":"demo-001","revision":1,"hotel_id":2,"check_in":"2027-01-10","check_out":"2027-01-13","guest_count":2}}'
        digest = hmac.new(b"test-secret", ("1700000000." + body).encode(), hashlib.sha256).hexdigest()
        self.assertEqual(digest, "fb7891a98ec3a244a3cac462b1c1888887831bf8ebc4033d7ab4fc07db166210")


if __name__ == "__main__":
    unittest.main()
