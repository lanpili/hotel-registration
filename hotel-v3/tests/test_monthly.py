"""Run with python tests/test_monthly.py. Only temporary, synthetic SQLite data."""
import io
import json
import shutil
import sqlite3
import subprocess
import tempfile
import unittest
import zipfile
from pathlib import Path
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]


class Monthly(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        for f in ROOT.glob("*.php"):
            shutil.copy(f, self.root)
        self.php('require "app.php";')
        self.db = sqlite3.connect(self.root / "private/hotel.sqlite")
        self.addCleanup(self.db.close)
        self.db.executescript("""
            INSERT INTO hotels(name,slug,folder_key,created_at,active)
            VALUES('=A&B<test>','one','one','',1),('Two','two','two','',0);
            INSERT INTO admins VALUES(1,'tester','synthetic-stamp');
        """)

    def php(self, code):
        p = subprocess.run(["php", "-d", "session.save_path=.", "-r", code],
                           cwd=self.root, capture_output=True)
        self.assertEqual(p.returncode, 0, p.stderr.decode())
        self.assertFalse(p.stderr, p.stderr.decode())
        return p.stdout

    def invoke(self, code, query="", auth=True):
        self.db.commit()
        self.assertTrue((self.root / "monthly.php").exists(), "missing monthly module")
        setup = f'parse_str("{query}",$_GET);require "app.php";require_once "monthly.php";'
        if auth:
            setup += '$_SESSION["admin_id"]=1;$_SESSION["auth_stamp"]="synthetic-stamp";'
        return self.php(setup + code)

    def stay(self, ref, start, end, nations, *, hotel=1, actual=None, count=None, deleted=None, names=None):
        a, b = start + "T16:00", end + "T10:00"
        c, d = (a, b) if actual is None else actual
        booking = self.db.execute("""INSERT INTO bookings(reference,hotel_id,arrival,departure,
            actual_arrival,actual_departure,guest_count,created_at,deleted_at)
            VALUES (?,?,?,?,?,?,?,'',?)""", (ref, hotel, a, b, c, d, count or len(nations), deleted))
        for i, nation in enumerate(nations):
            name = names[i] if names else f"PRIVATE-{ref}-{i}"
            self.db.execute("""INSERT INTO guests(booking_id,name,nationality,address,contact)
                VALUES (?,?,?,'PRIVATE','PRIVATE')""", (booking.lastrowid, name, nation))

    def report(self, hotel=0, month="2024-02"):
        data = self.invoke(f'echo json_encode(monthly_report("{month}",{hotel}));')
        self.assertNotIn(b"PRIVATE", data)
        return json.loads(data)

    def test_actual_nights_union_by_property_and_clip_checkout(self):
        self.stay("A", "2024-01-30", "2024-02-03", ["Japan", "us"])
        self.stay("B", "2024-02-02", "2024-02-04", ["日本"])
        self.stay("C", "2024-02-29", "2024-03-03", ["USA"], hotel=2)
        self.stay("D", "2024-01-01", "2024-02-01", ["China"])
        self.stay("E", "2024-02-04", "2024-02-06", ["China"], deleted="removed")
        self.stay("F", "2024-02-01", "2024-02-02", ["Japan"], hotel=2)
        self.stay("G", "2024-02-01", "2024-02-03", ["China"],
                  actual=("2024-03-01T15:00", "2024-03-03T09:00"))
        total = self.report()["total"]["actual"]
        self.assertEqual([total[k] for k in ("groups", "nights", "guests", "guest_nights")], [4, 5, 5, 8])
        self.assertEqual(total["nations"], {"Japan": [3, 5], "United States": [2, 3]})
        single = self.report(1)
        self.assertEqual(list(single["properties"]), ["1"])
        self.assertEqual(single["total"]["actual"]["nights"], 3)
        self.assertEqual(self.report(2, "2024-03")["total"]["actual"]["nights"], 2)

    def test_unconfirmed_stays_never_supply_actual_nights(self):
        self.stay("P", "2024-02-27", "2024-03-01", ["China"], actual=("", ""))
        self.stay("Q", "2024-02-28", "2024-03-03", ["Japan"], actual=("2024-03-01T16:00", ""))
        self.stay("R", "2024-02-11", "2024-02-12", ["Japan"], actual=("2024-02-30T12:00", "2024-03-01T11:00"))
        self.stay("S", "2024-02-15", "2024-02-15", ["Japan"], actual=("2024-02-15T01:00", "2024-02-15T10:00"))
        self.stay("T", "2024-02-18", "2024-02-19", ["Japan"])
        self.stay("U", "2099-12-30", "2100-01-02", ["Japan"])
        report = self.report()
        self.assertEqual(report["total"]["actual"]["groups"], 1)
        plan = report["total"]["planned"]
        self.assertEqual([plan[k] for k in ("groups", "nights", "guests", "guest_nights")], [3, 4, 3, 6])
        issues = {r["reference"]: r["issues"] for r in report["review"].values()}
        self.assertIn("missing_actual", issues["P"])
        self.assertIn("missing_actual", issues["Q"])
        self.assertIn("invalid_actual", issues["R"])
        self.assertIn("zero_nights", issues["S"])
        future = self.report(1, "2099-12")
        self.assertEqual(future["total"]["actual"]["groups"], 0)
        self.assertEqual(future["total"]["planned"]["nights"], 2)

    def test_review_for_unknown_occupants_duplicates_and_split_groups(self):
        self.stay("A", "2024-02-01", "2024-02-03", ["日本", ""], count=3, names=["  TEST One ", ""])
        self.stay("B", "2024-02-01", "2024-02-03", ["Japan"], names=["test  one"])
        self.stay("C", "2024-02-01", "2024-02-03", ["Japan"], names=["Two"])
        self.stay("D", "2024-02-03", "2024-02-04", ["Japan"], names=["Two"])
        self.stay("E", "2024-02-01", "2024-02-03", ["Japan"], names=["Two"], hotel=2)
        self.stay("F", "2024-02-07", "2024-02-08", [], count=2)
        self.stay("G", "2024-02-12", "2024-02-13", ["Japan", "Japan"], names=["Z", "Z"])
        report = self.report()
        issues = {r["reference"]: r["issues"] for r in report["review"].values()}
        self.assertNotIn("E", issues)
        for ref in "ABG":
            self.assertIn("duplicate", issues[ref])
        for ref in "CD":
            self.assertIn("split", issues[ref])
        for ref in "AF":
            self.assertIn("count_mismatch", issues[ref])
            self.assertIn("missing_nation", issues[ref])
        self.assertIn("missing_name", issues["A"])
        stats = report["properties"]["1"]["actual"]
        self.assertEqual(stats["groups"], 6)  # Never merge automatically
        self.assertEqual(stats["guests"], 10)
        self.assertEqual(stats["nations"][""], [4, 6])
        self.assertEqual(stats["guest_nights"], sum(v[1] for v in stats["nations"].values()))

    def test_panel_filters_localizes_escapes_and_links_to_the_right_hotel(self):
        self.stay("PA-001", "2024-02-01", "2024-02-04", ["US", "<b>Text</b>"], actual=("", ""))
        self.stay("PB-002", "2024-02-17", "2024-02-19", [""], hotel=2)
        for lang, labels in {
                "zh": ["实际住宿", "计划住宿", "登记组数", "美国", "人工核对"],
                "ja": ["宿泊実績", "宿泊予定", "宿泊日数", "宿泊者数", "延べ宿泊者数", "アメリカ"],
                "en": ["Actual stays", "Planned stays", "Guest-nights", "United States", "Manual review"]}.items():
            page = self.invoke("monthly_panel(1);", "month=2024-02&lang=" + lang).decode()
            for label in labels + ['name="month"', 'name="hotel_id"', 'name="scope"', 'name="xlsx"',
                                   "PA-001", "&lt;b&gt;Text&lt;/b&gt;", "=A&amp;B&lt;test&gt;"]:
                self.assertIn(label, page)
            for forbidden in ["PRIVATE", "<b>Text</b>", "PB-002"]:
                self.assertNotIn(forbidden, page)
        all_page = self.invoke("monthly_panel(1);", "month=2024-02&scope=all&lang=en").decode()
        self.assertIn("PB-002", all_page)
        self.assertIn("view=edit&amp;id=2&amp;hotel_id=2", all_page)
        self.assertIn("@media", all_page)
        self.assertIn("not a booking count", all_page)

    def test_scope_and_month_fail_closed(self):
        self.stay("CANARY", "2024-02-01", "2024-02-02", ["Japan"])
        for q in ["month[]=2024-02", "month=2024-13", "month=2024-02-01", "month=2024-02&scope[]=all",
                  "month=2024-02&hotel_id=1a", "month=2024-02&scope=other"]:
            out = self.invoke("monthly_panel(1);", "lang=en&" + q)
            self.assertIn(b"Invalid month or property", out)
            self.assertNotIn(b"CANARY", out)
        for hotel in [0, 123]:
            self.assertIn(b"Invalid month or property", self.invoke(f"monthly_panel({hotel});", "lang=en&scope=all"))
        out = self.invoke('monthly_panel(1);echo "UNSAFE";', "month=2024-02", auth=False)
        self.assertNotIn(b"UNSAFE", out)

    def test_xlsx_download_includes_numeric_data_labeled_sheets_and_no_formulas(self):
        self.stay("=SUM(1,2)", "2024-01-31", "2024-02-04", ["=1+1", "US"], actual=("", ""))
        self.stay("PB", "2024-02-28", "2024-03-03", ["Japan"], hotel=2)
        cmd = 'monthly_download(1);echo "UNSAFE";'
        q = "month=2024-02&lang=en&scope=all&xlsx=1"
        xlsx = self.invoke(cmd, q)
        self.assertTrue(xlsx.startswith(b"PK"))
        self.assertFalse(xlsx.endswith(b"UNSAFE"))
        with zipfile.ZipFile(io.BytesIO(xlsx)) as z:
            self.assertIsNone(z.testzip())
            parts = {p: ET.fromstring(z.read(p)) for p in z.namelist()}
            sheets = parts["xl/workbook.xml"].findall(".//{*}sheet")
            self.assertEqual([s.attrib["name"] for s in sheets], ["Actual stays", "Planned stays (unconfirmed)",
                "Nationality", "Manual review", "Counting rules"])
            for part in parts.values():
                self.assertIsNone(part.find(".//{*}f"))
                self.assertNotIn("PRIVATE", "".join(part.itertext()))
            def sheet(n):
                rows = parts[f"xl/worksheets/sheet{n}.xml"].findall(".//{*}row")
                return [[int(c.find("{*}v").text) if c.find("{*}v") is not None else "".join(c.itertext())
                         for c in row.findall("{*}c")] for row in rows]
            self.assertIn("2024-02", sheet(1)[0][0])
            self.assertEqual(sheet(1)[2][1:], [1, 2, 1, 2])
            self.assertEqual(sheet(2)[2][1:], [1, 3, 2, 6])
            self.assertIn("=1+1", [r[2] for r in sheet(3)[2:]])
            self.assertIn("=SUM(1,2)", sheet(4)[2])
            self.assertIn("not a booking count", sheet(5)[2][0])
        self.assertFalse(list((self.root / "private").glob("monthly-*")))
        self.assertNotIn(b"PK", self.invoke(cmd, q, auth=False))
        self.assertIn(b"Invalid month or property", self.invoke(cmd, "month=bad&lang=en"))

    def test_incomplete_dates_trigger_review_without_using_submission_time(self):
        self.stay("BAD-A", "2024-02-12", "2024-02-15", ["Japan"], actual=("", ""))
        self.stay("BAD-B", "2024-01-06", "2024-01-07", ["Japan"], actual=("2024-02-02T15:00", ""))
        self.stay("BAD-C", "2024-02-10", "2024-02-11", ["Japan"], actual=("", ""))
        self.db.execute("UPDATE bookings SET departure='' WHERE reference='BAD-A'")
        self.db.execute("UPDATE bookings SET arrival='', departure='' WHERE reference='BAD-B'")
        self.db.execute("UPDATE bookings SET arrival='', departure='', created_at='2024-02-03' WHERE reference='BAD-C'")
        report = self.report()
        self.assertEqual(report["total"]["actual"]["nights"], 0)
        self.assertEqual(report["total"]["planned"]["nights"], 0)
        self.assertEqual(len(report["review"]), 2)
        self.assertEqual({row["reference"] for row in report["review"].values()}, {"BAD-A", "BAD-B"})
        for row in report["review"].values():
            self.assertIn("invalid_plan", row["issues"])
            self.assertEqual(row["mode"], "excluded")

    def test_full_month_and_year_boundary_for_separate_scopes(self):
        self.stay("LONG", "2023-11-25", "2024-02-05", ["China", "Japan"])
        self.stay("CHECKOUT", "2023-12-30", "2024-01-01", ["Japan"])
        self.stay("SCHEDULE", "2024-01-29", "2024-02-02", ["UK"], actual=("", ""))
        january = self.report(1, "2024-01")["total"]
        self.assertEqual(january["actual"]["groups"], 1)
        self.assertEqual(january["actual"]["nights"], 31)
        self.assertEqual(january["actual"]["guest_nights"], 62)
        self.assertEqual(january["planned"]["nations"], {"United Kingdom": [1, 3]})
        no_stays = self.report(2, "2024-01")["total"]
        for stats in no_stays.values():
            self.assertEqual([stats[k] for k in ("groups", "nights", "guests", "guest_nights")], [0, 0, 0, 0])
        xlsx = self.invoke('monthly_download(2);', "month=2024-01&hotel_id=2&lang=ja&xlsx=1")
        with zipfile.ZipFile(io.BytesIO(xlsx)) as z:
            self.assertNotIn(b"SCHEDULE", z.read("xl/worksheets/sheet4.xml"))
            self.assertIn("宿泊実績", z.read("xl/workbook.xml").decode())
            self.assertNotIn("全施設合計", z.read("xl/worksheets/sheet1.xml").decode())


if __name__ == "__main__":
    unittest.main()
