"""Synthetic Hostex state; exercise the real CLI worker and both SQLite stores."""
import json
import test_guest
import test_hostex_sync


class Progress(test_guest.Site):
    worker = test_hostex_sync.Sync.worker
    queue = test_hostex_sync.Sync.queue

    def setUp(self):
        super().setUp()
        (self.root / 'hostex.php').write_text(r"""<?php
        function hx_dir(bool $create):string { return PRIVATE_DIR; }
        function hx_config():array {
            return json_decode(file_get_contents('flags'),true)+['enabled'=>true,
                'mapping'=>[42=>2], 'base_url'=>'https://site.invalid/'];
        }
        function hx_api(string $method,string $path,array $params=[]):array {
            $r=json_decode(file_get_contents('remote'),true);
            if($path==='reservations')return ['reservations'=>[$r]];
            if($method==='GET')return ['custom_fields'=>$r['custom_fields']];
            file_put_contents('writes',json_encode([$method,$path,$params])."\n",FILE_APPEND);
            if($method==='PATCH')$r['custom_fields']=$params['custom_fields']+$r['custom_fields'];
            elseif($method==='POST')$r['tags'][]=$params['tag_name'];
            elseif($method==='DELETE')$r['tags']=array_values(array_diff($r['tags'],[$params['tag_name']]));
            if(!file_exists('ignore-'.$method))file_put_contents('remote',json_encode($r));
            return [];
        }
        """)
        self.remote = self.root / 'remote'
        self.remote.write_text(json.dumps(dict(stay_code='S', reservation_code='R', property_id=42,
            check_in_date='2099-01-01', check_out_date='2099-01-03', number_of_guests=3,
            status='accepted', custom_fields={'other':'keep'}, tags=['VIP','登记完成'])))
        self.flags = self.root / 'flags'
        self.flags.write_text('{"progress":true}')
        self.log = self.root / 'writes'

    def order(self):
        return json.loads(self.remote.read_text())

    def scan(self):
        self.queue().executescript('UPDATE scan SET due=0;')
        return self.worker()

    def test_representative_real_submission_mismatch(self):
        import re
        from urllib.request import urlopen
        self.worker()
        path=self.order()['custom_fields']['registration_link'].split('?')[1]
        def payload(action):
            with urlopen(self.url+'index.php?lang=en&'+path) as page:
                keys=dict(re.findall(r'name="(reference|r|party_version|form_issued_at|form_signature)" value="([a-zA-Z0-9_-]+)"',page.read().decode()))
            return dict(self.data,**keys,action=action,hotel='two')
        self.log.unlink()
        self.assertEqual(self.post(payload('party_save'),test_guest.PDF)[0],200)
        self.assertFalse(self.log.exists())
        submitted=dict(payload('party_submit'),upload_count='0')
        self.assertEqual(self.post(submitted)[0],200)
        self.worker()
        order=self.order()
        self.assertEqual(order['number_of_guests'],3)
        self.assertEqual(order['custom_fields']['registration_progress'],'1/1')
        self.assertEqual(order['custom_fields']['registration_status'],'complete')
        self.assertEqual(self.post(submitted)[0],200)
        self.assertEqual(len(self.log.read_text().splitlines()),1)
        self.flags.write_text('{"progress":true,"tags":true}')
        for count, label in [(3,'人数待核对'),(1,'登记完成'),(4,'人数待核对'),(1,'登记完成')]:
            self.remote.write_text(json.dumps(dict(self.order(), number_of_guests=count, adults=5)))
            self.assertEqual(self.scan()['pending'], 0)
            self.assertEqual(self.order()['tags'], ['VIP',label])
            self.assertEqual(self.order()['custom_fields']['registration_progress'],'1/1')

    def test_channel_replaces_count(self):
        self.worker()
        self.book(2)
        for count,status in ((3,'partial'),(2,'complete'),(3,'partial')):
            self.remote.write_text(json.dumps(dict(self.order(),number_of_guests=count)))
            self.scan()
            fields=self.order()['custom_fields']
            self.assertEqual(fields['registration_progress'],f'2/{count}')
            self.assertEqual(fields['registration_status'],status)
            self.assertEqual(self.db.execute('SELECT guest_count FROM bookings').fetchone()[0],2)

    def test_progress(self):
        self.worker()
        fields = self.order()['custom_fields']
        self.assertEqual(fields.pop('registration_status', None), 'pending')
        self.assertTrue(fields.pop('registration_link').startswith('https://site.invalid/?r='))
        self.assertEqual(fields, dict(other='keep', registration_progress='0/3', registration_remaining='3'))
        self.assertEqual(self.order()['tags'], ['VIP','登记完成'])
        self.log.unlink()
        self.scan()
        self.assertFalse(self.log.exists())

    def book(self, n):
        self.db.executescript(f"""INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at,invitation_id)
            SELECT 'Example',2,'2099-01-01T15:00','2099-01-03T10:00',{n},'',id FROM invitations;""")
        self.db.executescript("INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');" * n)

    def test_scan_and_readback(self):
        self.worker()
        self.book(2)
        # Exercise scan reconciliation independently of the optional local triggers.
        if self.db.execute("SELECT 1 FROM sqlite_master WHERE name='hostex_dirty'").fetchone():
            self.db.executescript('DELETE FROM hostex_dirty;')
        self.log.unlink()
        (self.root/'ignore-PATCH').touch()
        self.assertEqual(self.scan()['last_error'], 'hostex_verify')
        self.assertEqual(json.loads(self.log.read_text()), ['PATCH','reservations/S/custom_fields',
            {'custom_fields':dict(registration_status='partial',registration_progress='2/3',registration_remaining='1')}])
        (self.root/'ignore-PATCH').unlink()
        self.queue().executescript('UPDATE jobs SET due=0;')
        self.worker()
        self.assertEqual(self.order()['custom_fields']['registration_status'], 'partial')

    def test_tags_only_drift_and_retry(self):
        self.worker()
        self.flags.write_text('{"progress":true,"tags":true}')
        self.log.unlink()
        (self.root/'ignore-POST').touch()
        self.assertEqual(self.scan()['last_error'], 'hostex_verify')
        (self.root/'ignore-POST').unlink()
        self.queue().executescript('UPDATE jobs SET due=0;')
        self.worker()
        self.assertEqual(self.order()['tags'], ['VIP','未登记'])
        self.assertNotIn('PATCH', self.log.read_text())
        self.log.unlink()
        self.book(3)
        self.scan()
        self.assertEqual(self.order()['tags'], ['VIP','登记完成'])
        self.assertEqual(self.order()['custom_fields']['registration_status'], 'complete')
        self.log.unlink()
        self.scan()
        self.assertFalse(self.log.exists())

    def test_registration_shutdown(self):
        from urllib.request import Request, urlopen
        feed = test_hostex_sync.Sync.enable_feed(self)
        self.worker()
        q = self.queue()
        q.executescript("INSERT INTO jobs(stay,reservation,due) VALUES('X','X',0),('Y','Y',0);")
        (self.root/'change.php').write_text("""<?php
            define('REG_API',true); require 'app.php';
            $db->exec("BEGIN; INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at,invitation_id)
                SELECT 'Example',2,'2099-01-01T15:00','2099-01-03T10:00',2,'',id FROM invitations;INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');INSERT INTO guests(booking_id,name,nationality,address,contact,sex,age,passport_mode,previous_place,next_place) VALUES(1,'Demo','Japan','Address','Phone','other',20,'domestic','A','B');");
            $db->exec(isset($_POST['rollback'])?'ROLLBACK':'COMMIT');
            echo 'ok';""")
        self.log.unlink()
        for data in (b'rollback=1',b'commit=1'):
            with urlopen(Request(self.url+'change.php',data),timeout=3) as response:
                self.assertEqual(response.read(), b'ok')
            with urlopen(self.page_url,timeout=3): pass
            if data.startswith(b'rollback'): self.assertFalse(self.log.exists())
        self.assertEqual(self.order()['custom_fields']['registration_progress'], '2/3')
        self.assertEqual(json.loads(feed.read_text())['events'],[])
        self.assertEqual(q.execute('SELECT sum(attempts) FROM jobs').fetchone(),(0,))
        self.assertEqual(self.db.execute('SELECT * FROM hostex_dirty').fetchall(),[])

    def test_dirty_preserves_backoff_and_unmapped(self):
        self.worker()
        self.book(1)
        self.db.executescript("""CREATE TABLE IF NOT EXISTS hostex_dirty(invitation_id INTEGER PRIMARY KEY,generation INTEGER NOT NULL);
            INSERT OR REPLACE INTO hostex_dirty SELECT id,5 FROM invitations;""")
        q = self.queue()
        q.executescript("UPDATE scan SET due=9999999999; UPDATE managed SET hotel=1;")
        self.worker()
        self.assertEqual(self.db.execute('SELECT generation FROM hostex_dirty').fetchall(), [(5,)])
        q.executescript("""UPDATE managed SET hotel=2;
            INSERT INTO jobs(stay,reservation,due,attempts) VALUES('S','R',9999999999,3);""")
        self.worker()
        self.assertEqual(q.execute('SELECT due,attempts FROM jobs').fetchall(), [(9999999999,3)])
        self.assertEqual(self.db.execute('SELECT * FROM hostex_dirty').fetchall(), [])
        q.executescript('DELETE FROM jobs;')
        self.db.executescript('INSERT INTO hostex_dirty SELECT id,6 FROM invitations;')
        self.worker()
        self.assertEqual(self.order()['custom_fields']['registration_progress'], '1/3')

    def test_capacity_conflict_is_job_failure_not_scan_failure(self):
        self.worker()
        self.book(4)
        self.log.unlink()
        health = self.scan()
        self.assertEqual(health['scan_failures'], 0)
        self.assertEqual(health['pending'], 1)
        self.assertFalse(self.log.exists())

    def test_missing_link_repair_independent_of_progress_error(self):
        self.worker()
        self.book(4)  # invalid party projection; the link is still independently repairable
        fields=self.order()['custom_fields']
        link=fields.pop('registration_link')
        self.remote.write_text(json.dumps(dict(self.order(),custom_fields=fields)))
        self.log.unlink()
        health=self.scan()
        self.assertEqual(self.order()['custom_fields'], dict(fields, registration_link=link))
        self.assertEqual(health['last_error'],'hostex_progress_conflict')
        self.assertEqual(json.loads(self.log.read_text())[2],{'custom_fields':{'registration_link':link}})

    def test_daily_audit_repairs_stale_positive_list(self):
        self.flags.write_text('{}')
        status=self.worker()
        self.assertGreater(status.get('last_verified',0), 0)
        order=self.order()
        stub=self.root/'hostex.php'
        stub.write_text(stub.read_text().replace("['reservations'=>[$r]]", "['reservations'=>[json_decode(file_get_contents('list'),true)]]"))
        (self.root/'list').write_text(json.dumps(order))
        self.remote.write_text(json.dumps(dict(order,custom_fields={'other':'keep'})))
        self.log.unlink()
        self.queue().executescript('UPDATE link_checks SET checked=0;')
        self.assertEqual(self.scan()['pending'], 0)
        self.assertEqual(self.order(),order)
        self.assertEqual(len(self.log.read_text().splitlines()),1)

    def test_rebuild_managed_without_progress(self):
        self.flags.write_text('{}')
        self.worker()
        q=self.queue()
        q.executescript('DELETE FROM managed;')
        self.log.unlink()
        self.scan()
        self.assertEqual(q.execute('SELECT stay,reservation FROM managed').fetchall(), [('S','R')])
        self.assertFalse(self.log.exists())

    def test_default_off_and_cancel_only_revokes_link(self):
        self.flags.write_text('{"tags":true}')
        self.worker()
        self.assertEqual(set(self.order()['custom_fields']), {'other','registration_link'})
        self.flags.write_text('{"progress":true,"tags":true}')
        self.remote.write_text(json.dumps(dict(self.order(), status='cancelled')))
        self.log.unlink()
        self.scan()
        self.assertEqual(json.loads(self.log.read_text()), ['PATCH','reservations/S/custom_fields',
            {'custom_fields':{'registration_link':None}}])