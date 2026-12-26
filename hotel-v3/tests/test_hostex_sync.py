"""Real SQLite, webhook and worker; replace only the Hostex transport/config."""
import json
import sqlite3
import subprocess
import fcntl
import unittest
from urllib.error import HTTPError
from urllib.request import Request, urlopen

import test_guest


class Sync(test_guest.Site):
    def setUp(self):
        super().setUp()
        (self.root / 'hostex.php').write_text("""<?php
        $_SERVER['HTTPS']='on';
        function hx_dir(bool $create):string { return PRIVATE_DIR; }
        function hx_config():array { return ['enabled'=>true,'secret'=>'mock','token'=>'test',
            'mapping'=>[42=>2,43=>1], 'base_url'=>'https://site.invalid/stay/']; }
        function hx_api(string $method,string $path,array $params=[]):array {
            file_put_contents('calls',json_encode([$method,$path,$params])."\\n",FILE_APPEND);
            $data=json_decode(file_get_contents('remote'),true);
            if(file_exists('offline'))throw new Exception('private error');
            if($path==='reservations') {
                $data[1]['custom_fields']=file_exists('field')?json_decode(file_get_contents('field'),true)['custom_fields']:null;
                if(file_exists('lag'))$data[1]['custom_fields']=null;
                if(file_exists('thin'))unset($data[1]['custom_fields']);
                return ['reservations'=>$data];
            }
            if($method!=='PATCH' && $method!=='GET')throw new Exception('unsupported');
            $file=match($path){'reservations/A_1/custom_fields'=>'field','reservations/A_2/custom_fields'=>'field2'};
            if($method==='PATCH' && !file_exists('stale'))file_put_contents($file,json_encode($params));
            return file_exists($file)?json_decode(file_get_contents($file),true):['custom_fields'=>null];
        }
        """)
        self.order = dict(reservation_code='A', stay_code='A_1', property_id=42,
                          check_in_date='2099-01-01', check_out_date='2099-01-03',
                          number_of_guests=3, status='accepted', guest_name='PRIVATE_PERSON')
        self.save()

    def save(self, **changes):
        self.order.update(changes)
        (self.root / 'remote').write_text(json.dumps([dict(self.order, stay_code='B', property_id=99), self.order]))

    def hook(self, eid='event1', secret='mock', event='reservation_created', codes=None):
        if codes is None:
            codes = dict(reservation_code='A', stay_code='A_1')
        body = dict(event=event, event_id=eid, **codes,
                    property_id=43, ignored='PRIVATE_INPUT')
        req = Request(self.url+'hostex_webhook.php', json.dumps(body).encode(),
                      {'Content-Type':'application/json', 'Hostex-Webhook-Secret-Token':secret})
        try:
            with urlopen(req, timeout=3) as r:
                status = r.status
            # Single-threaded fixture: wait until post-ACK shutdown processing completes.
            with urlopen(self.page_url, timeout=3):
                return status
        except HTTPError as e:
            e.close()
            return e.code

    def test_reservation_only(self):
        (self.root/'remote').write_text(json.dumps([
            dict(self.order, reservation_code='OTHER', stay_code='A'), self.order,
            dict(self.order, stay_code='A_2')]))
        self.assertEqual(self.hook(codes={'reservation_code':'A'}),200)
        q = self.queue()
        q.executescript('update scan set due=9999999999;')
        self.assertEqual(q.execute('select stay from jobs').fetchall(), [('A_2',)])
        self.assertEqual(self.worker()['pending'],0)
        rows = self.db.execute('select order_id,token from invitations order by order_id').fetchall()
        self.assertEqual([r[0] for r in rows], ['A_1','A_2'])
        self.assertNotEqual(rows[0][1],rows[1][1])
        for (_, token), field in zip(rows, ['field','field2']):
            self.assertEqual(json.loads((self.root/field).read_text())['custom_fields']['registration_link'],
                             'https://site.invalid/stay/?r='+token)

    def test_nested_reservation_retry(self):
        (self.root/'remote').write_text(json.dumps([dict(self.order,reservation_code='OTHER')]*2))
        self.assertEqual(self.hook(codes={'data':{'reservation_code':'A'}}),200)
        q = self.queue()
        self.assertEqual(q.execute('select reservation,attempts from jobs').fetchall(), [('A',1)])
        self.save()
        q.executescript('update scan set due=9999999999; update jobs set due=0;')
        self.assertEqual(self.worker()['pending'],0)
        self.assertEqual(self.db.execute('select order_id from invitations').fetchall(), [('A_1',)])

    def test_webhook(self):
        self.assertEqual(self.hook(secret='wrong'), 403)
        self.assertFalse((self.root / 'calls').exists())
        self.assertEqual(self.hook(), 200)
        self.assertEqual(self.hook(), 200)
        hotel, source, order, token = self.db.execute('select hotel_id,source,order_id,token from invitations').fetchone()
        self.assertEqual((hotel,source,order), (2,'hostex','A_1'))
        self.assertEqual(json.loads((self.root/'field').read_text()),
                         {'custom_fields':{'registration_link':'https://site.invalid/stay/?r='+token}})
        self.assertEqual(len((self.root/'calls').read_text().splitlines()), 4)
        self.save(number_of_guests=4)
        self.assertEqual(self.hook('event2',event='reservation_cancelled'),200)
        self.assertEqual(self.db.execute('select guest_count,revision,token from invitations').fetchone(),(4,2,token))
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),1)
        self.save(status='cancelled')
        self.assertEqual(self.hook('event3'),200)
        self.assertEqual(self.db.execute('select status from invitations').fetchone(), ('cancelled',))
        self.assertNotIn(b'PRIVATE_', (self.root/'private/hostex.sqlite').read_bytes())

    def worker(self):
        p = subprocess.run(['php','hostex_worker.php'],cwd=self.root,capture_output=True,text=True)
        self.assertNotIn('private error',p.stdout+p.stderr)
        self.assertIn(p.returncode,(0,1),p.stderr)
        return json.loads(p.stdout)

    def queue(self):
        q = sqlite3.connect(self.root/'private/hostex.sqlite')
        self.addCleanup(q.close)
        return q

    def test_recovery(self):
        (self.root/'stale').touch()
        self.assertEqual(self.hook(),200)
        q = self.queue()
        self.assertEqual(q.execute('select attempts from jobs').fetchone(),(1,))
        (self.root/'stale').unlink()
        q.executescript('update jobs set due=0;')
        self.assertEqual(self.worker()['pending'],0)
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),2)
        self.assertEqual(self.db.execute('select count(*) from invitations').fetchone(),(1,))
        (self.root/'offline').touch()
        self.assertEqual(self.hook('event2'),200)
        for _ in range(5):
            q.executescript('update jobs set due=0;')
            status=self.worker()
        self.assertEqual(status['failed'],1)
        self.assertEqual(status['pending'],0)

    def test_reconcile(self):
        self.assertGreater(self.worker()['last_scan'],0)
        self.assertEqual(self.db.execute('select hotel_id from invitations').fetchall(),[(2,)])
        self.save(status='cancelled')
        self.queue().executescript('update scan set due=0;')
        self.worker()
        self.assertEqual(self.db.execute('select status from invitations').fetchall(),[('cancelled',)])
        self.assertIsNone(json.loads((self.root/'field').read_text())['custom_fields']['registration_link'])

    def test_reassignment(self):
        self.assertEqual(self.hook(),200)
        self.db.execute("insert into invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at) values(1,'other','A_1','other','2099-01-01','2099-01-03',2,123)")
        self.db.commit()
        self.save(property_id=43)
        self.assertEqual(self.hook('move'),200)
        self.assertEqual(self.db.execute('select hotel_id,status from invitations order by id').fetchall(),
                         [(2,'cancelled'),(1,'active'),(1,'active')])
        self.save(property_id=99)
        self.assertEqual(self.hook('unmap'),200)
        self.assertEqual(self.db.execute("select source from invitations where status='active'").fetchall(),[('other',)])
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),2)

    def test_lock_and_tick(self):
        with (self.root/'private/hostex.lock').open('w') as f:
            fcntl.flock(f,fcntl.LOCK_EX)
            self.assertEqual(self.hook(),200)
            self.assertEqual(self.hook('update'),200)
            self.assertFalse((self.root/'calls').exists())
            self.assertEqual(self.worker()['pending'],1)
        subprocess.run(['php','-r',"define('REG_API',true);require 'app.php';require 'integration.php';require 'hostex.php';require 'hostex_sync.php';hx_tick();hx_tick();"], cwd=self.root,check=True)
        self.assertEqual(self.db.execute('select count(*) from invitations').fetchone(),(1,))
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),1)

    def test_thin_order_and_missing_order(self):
        (self.root/'thin').touch()
        self.assertEqual(self.hook(),200)
        self.assertTrue((self.root/'field').exists())
        (self.root/'remote').write_text('[]')
        self.assertEqual(self.hook('delayed',event='reservation_cancelled'),200)
        self.assertEqual(self.db.execute('select status from invitations').fetchone(),('active',))
        self.assertEqual(self.queue().execute('select attempts from jobs').fetchone(),(1,))

    def test_lagging_reservation_avoids_feedback(self):
        self.assertEqual(self.hook(),200)
        (self.root/'lag').touch()
        self.assertEqual(self.hook('feedback',event='reservation_updated'),200)
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),1)
