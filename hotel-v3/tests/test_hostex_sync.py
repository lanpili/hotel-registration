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
            if(file_exists('filter') && $path==='reservations') {
                foreach(['check_in_date','check_out_date'] as $key) {
                    if(isset($params['start_'.$key]) && ($data[1][$key]<$params['start_'.$key]
                        || $data[1][$key]>$params['end_'.$key])) return ['reservations'=>[]];
                }
            } elseif(isset($params['start_check_in_date']) && !file_exists('near'))return ['reservations'=>[]];
            if(isset($params['start_check_out_date']) && file_exists('pages')) {
                $offset=$params['offset'];
                if($offset===100 && file_exists('throttle'))throw new RuntimeException('hostex_http_429');
                if($offset<(int)file_get_contents('pages'))return ['reservations'=>array_fill(0,100,$data[0])];
                unlink('pages');
                return ['reservations'=>[$data[1]]];
            }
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

    def enable_feed(self):
        name = 'events-' + 'ab'*24 + '.txt'
        subprocess.check_call(['php','-r',f'''define('PRIVATE_DIR',getcwd().'/private');
            require 'relay.php'; relay_db(true)->exec("UPDATE state SET marker='{name}'");
            relay_feed_refresh();'''], cwd=self.root)
        return self.root/name

    def test_update_feed(self):
        feed = self.enable_feed()
        def frame():
            return json.loads(feed.read_text())
        update = 'reservation_updated'
        self.assertEqual(self.hook(event=update,secret='wrong'),403)
        self.assertEqual(self.hook(event=update,codes=dict(reservation_code='A',stay_code=1)),400)
        self.assertEqual(self.hook('create'),200)
        self.assertEqual(self.hook('cancel',event='reservation_cancelled'),200)
        self.assertEqual(self.hook('thin',event=update,codes=dict(reservation_code='A')),200)
        self.assertEqual(frame()['events'],[])
        self.save(number_of_guests=4)
        for _ in range(2):
            self.assertEqual(self.hook(event=update),200)
        self.assertEqual(self.db.execute('SELECT guest_count FROM invitations').fetchone(),(4,))
        self.assertEqual(self.hook('next',event=update,codes=dict(data=self.order)),200)
        for _ in range(2):
            self.assertEqual(self.hook(None,event=update),200)
        events = frame()['events']
        self.assertEqual(len(events),4)
        for i,e in enumerate(events,1):
            self.assertIsInstance(e['timestamp'],int)
            self.assertEqual(e,dict(id=i,type=update,timestamp=e['timestamp'],reservation_code='A',stay_code='A_1'))
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),1)
        self.assertNotIn(b'PRIVATE_', (self.root/'private/relay.sqlite').read_bytes())

    def test_update_insert_retry(self):
        feed = self.enable_feed()
        relay = sqlite3.connect(self.root/'private/relay.sqlite')
        self.addCleanup(relay.close)
        relay.executescript("CREATE TRIGGER fail BEFORE INSERT ON events BEGIN SELECT RAISE(ABORT,'offline'); END;")
        for _ in range(2):
            self.assertEqual(self.hook(event='reservation_updated'),200)
        self.assertTrue((self.root/'field').exists())
        self.assertEqual(json.loads(feed.read_text())['events'],[])
        q = self.queue()
        self.assertEqual(q.execute('SELECT count(*) FROM reservation_outbox').fetchone(),(1,))
        relay.executescript('DROP TRIGGER fail;')
        # Simulate a crash after relay commit but before outbox acknowledgement.
        q.executescript("CREATE TRIGGER crash BEFORE DELETE ON reservation_outbox BEGIN SELECT RAISE(ABORT,'crash'); END;")
        self.worker()
        self.assertEqual(relay.execute('SELECT count(*) FROM events').fetchone(),(1,))
        self.assertEqual(q.execute('SELECT count(*) FROM reservation_outbox').fetchone(),(1,))
        q.executescript('DROP TRIGGER crash;')
        self.worker()
        self.assertEqual(q.execute('SELECT count(*) FROM reservation_outbox').fetchone(),(0,))
        self.assertEqual([e['type'] for e in json.loads(feed.read_text())['events']],['reservation_updated'])

    def test_update_revoked_outbox(self):
        feed = self.enable_feed()
        relay = sqlite3.connect(self.root/'private/relay.sqlite')
        self.addCleanup(relay.close)
        relay.executescript("CREATE TRIGGER fail BEFORE INSERT ON events BEGIN SELECT RAISE(ABORT,'offline'); END;")
        self.assertEqual(self.hook('old',event='reservation_updated'),200)
        import tempfile
        with tempfile.TemporaryDirectory() as secrets:
            subprocess.check_call(['php','-r',"""define('PRIVATE_DIR',getcwd().'/private');
                putenv('ARASHI_SECRET_DIR='.$argv[1]); require 'relay.php';
                relay_feed_update(relay_db(),'disable');""",secrets],cwd=self.root)
        self.enable_feed()
        relay.executescript('DROP TRIGGER fail;')
        self.worker()
        self.assertEqual(json.loads(feed.read_text())['events'],[])
        relay.executescript("CREATE TRIGGER fail BEFORE INSERT ON events BEGIN SELECT RAISE(ABORT,'offline'); END;")
        self.assertEqual(self.hook('another',event='reservation_updated'),200)
        relay.executescript('DROP TRIGGER fail;')
        config = self.root/'hostex.php'
        config.write_text(config.read_text().replace("'token'=>'test'","'token'=>'changed'"))
        self.worker()
        self.assertEqual(json.loads(feed.read_text())['events'],[])
        self.assertEqual(self.queue().execute('SELECT count(*) FROM reservation_outbox').fetchone(),(0,))

    def test_update_publication_retry(self):
        feed = self.enable_feed()
        feed.unlink()
        feed.mkdir()  # Atomic rename fails, but both queues must commit.
        self.assertEqual(self.hook(event='reservation_updated'),200)
        self.assertTrue((self.root/'field').exists())
        feed.rmdir()
        self.worker()
        events = json.loads(feed.read_text())['events']
        self.assertEqual([e['type'] for e in events],['reservation_updated'])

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

    def test_priority_over_scan_backlog(self):
        self.worker()
        (self.root/'remote').write_text(json.dumps([dict(self.order,reservation_code='OTHER',stay_code='B'),self.order]))
        q=self.queue()
        q.executescript("delete from jobs;insert into jobs(stay,reservation,due) values('S1','X',0),('S2','Y',0),('S3','Z',0);")
        (self.root/'field').unlink(missing_ok=True)
        self.assertEqual(self.hook(codes={'reservation_code':'A'}),200)
        self.assertTrue((self.root/'field').exists())
        self.assertEqual(q.execute('select sum(attempts) from jobs').fetchone()[0],0)

    def seed_backlog(self, count):
        self.worker()
        q=self.queue()
        q.executemany('INSERT INTO jobs(stay,reservation,due) VALUES(?,?,0)',
                      [(f'job{i}',f'R{i}') for i in range(count)])
        q.commit()
        transport=self.root/'hostex.php'
        transport.write_text(transport.read_text().replace("$data=json_decode(file_get_contents('remote'),true);", """
            if(file_exists('limited')) throw new RuntimeException('hostex_http_429');
            if(isset($params['reservation_code']) && str_starts_with($params['reservation_code'],'R')){
                $r=$params['reservation_code'];$s='job'.substr($r,1);
                return ['reservations'=>[['reservation_code'=>$r,'stay_code'=>$s,'property_id'=>42,
                  'status'=>'accepted','check_in_date'=>'2099-01-01','check_out_date'=>'2099-01-03','number_of_guests'=>1]]];
            }
            if(preg_match('~^reservations/(job[0-9]+)/custom_fields$~',$path,$m)){
                if($method==='PATCH')file_put_contents($m[1],json_encode($params));
                return is_file($m[1])?json_decode(file_get_contents($m[1]),true):['custom_fields'=>null];
            }
            $data=json_decode(file_get_contents('remote'),true);"""))
        (self.root/'calls').write_text('')
        return q

    def test_cli_drains_backlog_without_browser(self):
        q=self.seed_backlog(124)
        q.executescript("INSERT INTO jobs(stay,reservation,due,attempts) VALUES('later','wait',9999999999,2)")
        status=self.worker()
        self.assertEqual(status['pending'],1)
        self.assertEqual(q.execute('SELECT stay,attempts FROM jobs').fetchall(),[('later',2)])
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),124)
        self.assertEqual(q.execute('SELECT COUNT(*) FROM link_checks WHERE stay LIKE \'job%\'').fetchone(),(124,))
        for stay,token in self.db.execute("SELECT order_id,token FROM invitations WHERE order_id LIKE 'job%'"):
            self.assertEqual(json.loads((self.root/stay).read_text())['custom_fields']['registration_link'],
                             'https://site.invalid/stay/?r='+token)
        (self.root/'calls').write_text('')
        self.worker()
        self.assertEqual((self.root/'calls').read_text(),'')

    def test_burst_stops_on_throttle(self):
        q=self.seed_backlog(25)
        (self.root/'limited').touch()
        status=self.worker()
        self.assertEqual(len((self.root/'calls').read_text().splitlines()),1)
        self.assertEqual(status['pending'],25)
        self.assertEqual(status['last_error'],'hostex_http_429')
        self.assertEqual(q.execute('SELECT sum(attempts) FROM jobs').fetchone(),(1,))
        self.assertGreater(status['next_retry'],status['last_worker'])

    def test_cli_heartbeat(self):
        self.assertEqual(self.hook(),200)
        q=self.queue()
        self.assertEqual(q.execute('select last_worker from worker_health').fetchone()[0],0)
        self.assertGreater(self.worker()['last_worker'],0)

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

    def test_lock_and_worker(self):
        with (self.root/'private/hostex.lock').open('w') as f:
            fcntl.flock(f,fcntl.LOCK_EX)
            self.assertEqual(self.hook(),200)
            self.assertEqual(self.hook('update'),200)
            self.assertFalse((self.root/'calls').exists())
            self.assertEqual(self.worker()['pending'],1)
        self.worker()
        first = json.loads((self.root/'calls').read_text().splitlines()[0])
        self.assertEqual(first[2].get('reservation_code'),'A')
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

    def pages(self):
        return [args for _, _, args in map(json.loads, (self.root/'calls').read_text().splitlines())
                if 'start_check_out_date' in args]

    def test_near_priority(self):
        (self.root/'near').touch()
        q=self.queue()
        self.hook()
        (self.root/'field').unlink()
        q.executescript("UPDATE scan SET due=9999999999;" + ''.join(
            f"INSERT INTO jobs(stay,reservation,due) VALUES('S{j}','X',0);" for j in range(22)))
        status=self.worker()
        self.assertTrue((self.root/'field').exists())
        self.assertGreater(status['next_retry'],0)

    def test_schedule(self):
        from datetime import datetime, timedelta, timezone
        jst = timezone(timedelta(hours=9))
        status = self.worker()
        self.assertIn('next_near', status)
        self.assertEqual(datetime.fromtimestamp(status['next_full'], jst).strftime('%H:%M:%S'), '03:00:00')
        self.assertEqual(status['next_near'],status['last_near']+3600)
        log = self.root/'calls'
        log.write_text('')
        self.worker()
        self.assertEqual(log.read_text(), '')
        q = self.queue()
        q.executescript('UPDATE near_scan SET due=0;')
        (self.root/'offline').touch()
        failure = self.worker()
        self.assertEqual(failure['scan_failures'],1)
        self.assertEqual(failure['next_retry'],failure['next_near'])
        (self.root/'offline').unlink()
        self.worker()
        self.assertEqual(len(log.read_text().splitlines()),1)
        q.executescript('UPDATE near_scan SET due=0;')
        self.assertEqual(self.worker()['scan_failures'],0)
        first,retry = map(json.loads,log.read_text().splitlines())
        self.assertEqual(first,retry)
        today = datetime.now(jst).date()
        self.assertEqual(first[2]['start_check_in_date'], today.isoformat())
        self.assertEqual(first[2]['end_check_in_date'], (today+timedelta(days=6)).isoformat())

    def test_arrival_horizon_long_stay(self):
        from datetime import date, timedelta, timezone, datetime
        today = datetime.now(timezone(timedelta(hours=9))).date()
        horizon = date(today.year+1, today.month, 1)+timedelta(days=today.day-1)
        (self.root/'filter').touch()
        self.save(check_in_date=str(horizon), check_out_date=str(horizon+timedelta(days=410)))
        self.assertEqual(self.worker()['succeeded'], 1)
        initial = (self.root/'field').read_text()
        (self.root/'field').unlink()
        self.assertEqual(self.manual()['pending'], 0)
        self.assertEqual((self.root/'field').read_text(), initial)
        self.assertEqual(self.db.execute('SELECT count(*) FROM invitations').fetchone(), (1,))
        (self.root/'field').unlink()
        self.save(check_in_date=str(horizon+timedelta(days=1)))
        self.manual()
        self.assertFalse((self.root/'field').exists())

    def test_window_coverage(self):
        from datetime import date, timedelta, timezone, datetime
        today = datetime.now(timezone(timedelta(hours=9))).date()
        status = self.worker()
        start = today - timedelta(days=7)
        for page in self.pages():
            self.assertEqual(page['start_check_out_date'], start.isoformat())
            end = date.fromisoformat(page['end_check_out_date'])
            self.assertTrue(start <= end <= start + timedelta(days=27))
            start = end + timedelta(days=1)
        self.assertEqual(end, date(today.year+1, today.month, 1)+timedelta(days=today.day-1))
        self.assertIs(status['scanning'], False)
        self.assertEqual(status['succeeded'], 1)
        self.assertEqual(status['last_error'], '')

    def manual(self):
        return json.loads(subprocess.check_output(['php','-r',
            "define('REG_API',true);require 'app.php';require 'integration.php';"
            "require 'hostex.php';require 'hostex_sync.php';hx_manual_sync();echo json_encode(hx_health());"],
            cwd=self.root,text=True))

    def test_upgrade_pagination_and_resume(self):
        q = self.queue()
        q.executescript("""create table scan(id integer primary key, offset integer default 0,
            due integer default 0, failures integer default 0,last_scan integer default 0,
            last_success integer default 0);
            insert into scan values(1,400,0,0,123,456);""")
        (self.root/'pages').write_text('1800')
        (self.root/'throttle').touch()
        status = self.worker()
        self.assertEqual([p['offset'] for p in self.pages()], [0,100])
        self.assertEqual(status['last_error'], 'hostex_http_429')
        self.assertEqual((status['last_scan'],status['last_success']), (123,456))
        self.assertIs(status['scanning'], True)
        self.assertEqual(self.worker()['scan_failures'], 1)
        self.assertEqual(len(self.pages()), 2)
        (self.root/'throttle').unlink()
        self.assertTrue(self.manual()['scanning'])
        self.assertEqual(self.pages()[1], self.pages()[2])
        self.assertEqual(self.worker()['succeeded'], 1)
        self.assertEqual([p['offset'] for p in self.pages()[2:20]], list(range(100,1900,100)))
        self.assertFalse(self.worker()['scanning'])
        self.assertEqual(self.manual()['last_error'], '')
        self.assertEqual((self.root/'calls').read_text().count('PATCH'),1)

    def test_target_retry_only_known_stay(self):
        self.worker()
        (self.root/'field').unlink()
        log=self.root/'calls'
        log.write_text('')
        q=self.queue()
        q.executescript("INSERT INTO jobs(stay,reservation,due,state,attempts) VALUES('Z','B',0,'failed',6);")
        def retry(stay):
            return subprocess.check_output(['php','-r',
                "define('REG_API',true);require 'app.php';require 'integration.php';"
                "require 'hostex.php';require 'hostex_sync.php';require 'hostex_panel.php';"
                "$_POST['stay']=$argv[1];try { hostex_admin('hostex_retry');echo 'done'; }"
                "catch(Throwable $e) { echo $e->getMessage(); }",stay],cwd=self.root,text=True)
        self.assertEqual(retry('unknown'), 'hostex_unknown_stay')
        self.assertEqual(log.read_text(),'')
        (self.root/'stale').touch()
        self.assertEqual(retry('A_1'),'hostex_verify')
        (self.root/'stale').unlink()
        self.assertEqual(retry('A_1'),'done')
        self.assertTrue((self.root/'field').exists())
        self.assertEqual(q.execute('SELECT stay,state,attempts FROM jobs').fetchall(), [('Z','failed',6)])
        self.assertNotIn('start_check_',log.read_text())
        self.assertNotIn('"reservation_code":"B"',log.read_text())

    def test_manual_retries_failed(self):
        (self.root/'offline').touch()
        self.assertEqual(self.hook(),200)
        q = self.queue()
        q.executescript("update jobs set attempts=5,due=0; update scan set due=9999999999; update near_scan set due=9999999999;")
        status = self.worker()
        self.assertEqual(status['failed'], 1)
        self.assertEqual(status['last_error'], 'hostex_job')
        (self.root/'offline').unlink()
        status = self.manual()
        self.assertEqual((status['failed'],status['succeeded'],status['last_error']), (0,1,''))
        self.assertGreater(status['last_scan'],0)

    def test_manual_reports_busy(self):
        with (self.root/'private/hostex.lock').open('w') as f:
            fcntl.flock(f,fcntl.LOCK_EX)
            result = subprocess.check_output(['php','-r',
                "define('REG_API',true);require 'app.php';require 'integration.php';"
                "require 'hostex.php';require 'hostex_sync.php';"
                "try { hx_manual_sync(); } catch(Throwable $e) { echo $e->getMessage(); }"],
                cwd=self.root,text=True)
            self.assertEqual(result, 'hostex_busy')

    def test_manual_preserves_backoff_and_scope(self):
        (self.root/'stale').touch()
        self.assertEqual(self.hook(),200)
        q = self.queue()
        before = q.execute('select stay,generation,attempts,due from jobs').fetchall()
        status = self.manual()
        self.assertEqual(status['last_error'], 'hostex_verify')
        self.assertEqual(before,q.execute('select stay,generation,attempts,due from jobs').fetchall())
        self.assertEqual(status['pending'],1)
        (self.root/'stale').unlink()
        self.save(number_of_guests=5)
        q.executescript('update jobs set due=0;')
        self.assertEqual(self.worker()['succeeded'],1)
        self.assertEqual(self.db.execute('select guest_count from invitations').fetchall(),[(5,)])