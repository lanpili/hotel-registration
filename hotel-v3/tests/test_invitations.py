import json
import hashlib
import socket
import time
import http.client
import os
import shutil
import sqlite3
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class Invitations(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        for name in ('invitations.php', 'version.php', 'schema_migrations.php', 'invitation_api.php','roster.php'):
            if (ROOT / name).exists():
                shutil.copy(ROOT / name, self.root)

    def php(self, code):
        return subprocess.check_output(['php', '-r', code], cwd=self.root, text=True).strip()

    def test_validity(self):
        self.assertTrue((self.root / 'invitations.php').exists())
        self.assertEqual(self.php("require 'invitations.php'; echo (int)invitation_token_validity('0123456789_-abcd'), (int)invitation_token_validity('0123456789_-abc!');"), '10')

    def migrate(self, target=4):
        self.php(f"require 'schema_migrations.php'; $db=new SQLite3('private/hotel.sqlite'); $db->enableExceptions(true); run_v3_schema_migrations($db,(int)$db->querySingle('SELECT value FROM app_meta'),{target},v3_schema_migrations());")

    def fixture(self, target=4):
        (self.root / 'private').mkdir()
        self.db = sqlite3.connect(self.root / 'private/hotel.sqlite')
        self.addCleanup(self.db.close)
        self.db.executescript("""
        CREATE TABLE app_meta(key TEXT PRIMARY KEY,value TEXT);
        INSERT INTO app_meta VALUES('schema_version','1');
        CREATE TABLE settings(key TEXT,value TEXT);
        INSERT INTO settings VALUES('integration_api','1');
        CREATE TABLE hotels(id INTEGER PRIMARY KEY,active INTEGER,folder_key TEXT);
        CREATE TABLE guests(id INTEGER PRIMARY KEY,booking_id INTEGER,name TEXT,nationality TEXT,address TEXT,contact TEXT,sex TEXT,age INTEGER,passport_mode TEXT,previous_place TEXT,next_place TEXT);
        CREATE TABLE files(guest_id INTEGER,stored_name TEXT,size INTEGER);
        INSERT INTO hotels(id,active) VALUES(1,1),(2,1);
        CREATE TABLE bookings(id INTEGER PRIMARY KEY,hotel_id INTEGER,reference TEXT,arrival TEXT,departure TEXT,
          actual_arrival TEXT,actual_departure TEXT,guest_count INTEGER,deleted_at TEXT);
        INSERT INTO bookings VALUES(1,1,'abc','2030-01-01T15:00','2030-01-03T11:00','2030-01-02T15:00','',3,NULL);
        """)
        self.migrate(target)
        self.db.executescript("INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');")

    def test_upgrade(self):
        self.fixture(3)
        self.migrate()
        self.assertEqual(self.db.execute('SELECT cin,cout,old_in FROM integration_changes ORDER BY seq DESC').fetchone(),
                         ('2030-01-02','2030-01-03','2030-01-01'))
        self.assertIsNone(self.db.execute("SELECT 1 FROM sqlite_master WHERE name='integration_outbox'").fetchone())
        self.assertIsNone(self.db.execute('SELECT invitation_id FROM bookings').fetchone()[0])
        self.assertEqual(self.php("require 'version.php'; echo APP_VERSION, ':', APP_SCHEMA_VERSION;"), '4.2.0:6')

    def test_invalid_legacy_correction(self):
        self.fixture(3)
        self.db.execute("UPDATE bookings SET actual_arrival='2030-02-01T16:00'")
        self.db.commit()
        self.migrate()
        self.assertEqual(self.db.execute('SELECT cin,cout FROM integration_changes ORDER BY seq DESC').fetchone(),('2030-01-01','2030-01-03'))

    def test_fresh_install(self):
        for src in ROOT.glob('*.php'):
            shutil.copy(src, self.root)
        result = self.php("ini_set('session.save_path',getcwd()); require 'app.php'; echo $db->querySingle(\"SELECT value FROM app_meta WHERE key='schema_version'\"), ':', $db->querySingle('SELECT count(*) FROM invitations');")
        self.assertEqual(result,'6:0')
        from contextlib import closing
        with closing(sqlite3.connect(self.root / 'private/hotel.sqlite')) as db:
            self.assertIn(('invitation_id','invitations'), [(x[3],x[2]) for x in db.execute('PRAGMA foreign_key_list(bookings)')])

    def test_default_off(self):
        self.serve(enabled=False)
        self.request(self.order,403)
        self.assertEqual(self.db.execute('SELECT count(*) FROM invitations').fetchone()[0],0)

    def test_revoked(self):
        self.serve()
        self.db.execute("UPDATE integration_tokens SET revoked_at='now'")
        self.db.commit()
        self.request(self.order,401)
        self.request(status=401)

    def serve(self, enabled=True):
        self.fixture()
        self.bearer = 'a' * 48
        self.secret = 'b' * 48
        self.db.execute("INSERT INTO integration_tokens(token_hash,hotel_ids,created_at) VALUES(?,'[1]','')",
                        (hashlib.sha256(self.bearer.encode()).hexdigest(),))
        self.db.commit()
        self.assertTrue((self.root / 'invitation_api.php').exists())
        (self.root / 'router.php').write_text("<?php $_SERVER['HTTPS']='on'; $_SERVER['SCRIPT_NAME']='/stay/invitation_api.php'; require 'invitation_api.php';")
        with socket.socket() as s:
            s.bind(('127.0.0.1', 0))
            self.port = s.getsockname()[1]
        server = subprocess.Popen(['php','-S',f'127.0.0.1:{self.port}','router.php'], cwd=self.root,
                                  env=dict(os.environ, ARASHI_INVITATION_KEY=self.secret if enabled else ""), stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, 4)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',self.port),timeout=1):
                    break
            except OSError:
                time.sleep(.02)
        self.key = dict(hotel_id=1,source='ota',order_id='001')
        self.order = dict(self.key,arrival='2099-01-01',departure='2099-01-03',guest_count=4)

    def request(self, data=None, status=200, write=True):
        conn = http.client.HTTPConnection('127.0.0.1',self.port,timeout=3)
        headers = {'Host':'evil.invalid','Authorization':'Bearer '+self.bearer,'Content-Type':'application/json'}
        if write:
            headers['X-Invitation-Key'] = self.secret
        if data is None:
            conn.request('GET','/stay/invitation_api.php?hotel_id=1&source=ota&order_id=001',headers=headers)
        else:
            conn.request('POST','/stay/invitation_api.php',json.dumps(data),headers)
        response = conn.getresponse()
        body = response.read()
        conn.close()
        self.assertEqual(response.status,status,body)
        return json.loads(body).get('data')

    def test_authenticated_failures_consume_quota(self):
        self.serve()
        self.request(status=404, write=False)
        self.assertEqual(self.db.execute('SELECT hits FROM integration_rate').fetchone(), (1,))
        self.db.execute('UPDATE integration_rate SET hits=119')
        self.db.commit()
        self.request(dict(self.order, hotel_id=2), 403)
        self.request(self.order, 429)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM invitations').fetchone(), (0,))

    def test_failed_url_rolls_back_insert_but_counts_hit(self):
        self.serve()
        (self.root / 'router.php').write_text("<?php $_SERVER['HTTPS']='on'; $_SERVER['SCRIPT_NAME']='invalid'; require 'invitation_api.php';")
        self.request(self.order, 500)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM invitations').fetchone(), (0,))
        self.assertEqual(self.db.execute('SELECT hits FROM integration_rate').fetchone(), (1,))

    def test_order(self):
        self.serve()
        self.request(self.order,403,False)
        self.request(dict(self.order,hotel_id=2),403)
        self.request(dict(self.order,arrival='2099-02-30'),400)
        first = self.request(self.order)
        cutoff=int(self.php("echo strtotime('2099-01-03 11:00:00 Asia/Tokyo');"))
        self.assertEqual(first['expires_at'],cutoff)
        self.assertEqual(self.php(f"require 'invitations.php'; $db=new SQLite3('private/hotel.sqlite');$t=$db->querySingle('select token from invitations');$db->exec('update invitations set expires_at=expires_at+46800');foreach([{cutoff}-1,{cutoff},{cutoff}+1] as $now)echo (int)(invitation_resolve($t,$now)!==null);"),'100')
        self.assertRegex(first['url'],r'^/stay/\?r=[a-zA-Z0-9_-]{16}$')
        self.assertEqual(first,self.request(self.order))
        token = first['url'].split('=')[1]
        def resolve():
            return self.php(f"require 'invitations.php'; $db=new SQLite3('private/hotel.sqlite'); echo invitation_resolve('{token}')['revision']??'none';")
        self.assertEqual(resolve(),'1')
        self.db.execute('UPDATE bookings SET invitation_id=?',(first['id'],))
        self.db.commit()
        progress = self.request(write=False)
        self.assertNotIn('url',progress)
        self.assertEqual(progress['progress'],3)
        self.request(dict(self.order,guest_count=2),409)
        self.assertEqual(self.request(write=False)['guest_count'],4)
        self.db.execute("UPDATE bookings SET deleted_at='now'")
        self.db.execute('UPDATE hotels SET active=0')
        self.db.commit()
        self.assertEqual(resolve(),'none')
        self.db.execute('UPDATE hotels SET active=1')
        self.db.commit()
        changed = self.request(dict(self.order,departure='2099-01-04'))
        self.assertEqual((changed['url'],changed['revision'],changed['progress']),(first['url'],2,0))
        cancelled = self.request(dict(self.key,action='cancel'))
        self.assertEqual(cancelled['revision'],3)
        self.assertEqual(cancelled,self.request(dict(self.key,action='cancel')))
        self.assertEqual(resolve(),'none')
        self.request(self.order,409)

    def test_shortened_stay_closes_original_link(self):
        self.serve()
        self.request(self.order)
        changed=self.request(dict(self.order, arrival='2020-01-01',departure='2020-01-03'))
        self.assertEqual(changed['status'],'expired')
        self.assertNotIn('url',changed)
        self.assertEqual(self.request(write=False)['departure'],'2020-01-03')

    def test_expiry(self):
        self.serve()
        self.request(self.order)
        self.db.execute('UPDATE invitations SET expires_at=1')
        self.db.commit()
        self.assertEqual(self.request()['status'],'expired')
        self.assertEqual(self.php("require 'invitations.php'; $db=new SQLite3('private/hotel.sqlite'); echo (int)is_null(invitation_resolve($db->querySingle('SELECT token FROM invitations')));"),'1')