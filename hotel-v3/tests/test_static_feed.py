import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
import unittest


class StaticFeed(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.site = Path(tmp.name)/'site'
        self.site.mkdir()
        for path in Path(__file__).resolve().parents[1].glob('*.php'):
            shutil.copy(path, self.site)
        (Path(tmp.name)/'private').mkdir(mode=0o700)
        self.env = dict(os.environ, ARASHI_SECRET_DIR=tmp.name+'/private')
        self.salt = 'ab'*24
        self.marker = self.site/f'relay-{self.salt}.txt'
        self.feed = self.site/f'events-{self.salt}.txt'
        self.php(f"relay_db(true)->exec(\"UPDATE state SET marker='{self.marker.name}'\");")

    def php(self, code):
        return subprocess.check_output(['php', '-r', "require_once 'relay.php';require_once 'bot_key.php';"+code],
                                       cwd=self.site, env=self.env, text=True)

    def decode(self):
        return json.loads(self.feed.read_bytes())

    def enable(self):
        self.php("relay_feed_update(relay_db(),'enable');")
        name = self.php("echo relay_health()['marker'];")
        self.assertRegex(name, r'^events-[0-9a-f]{48}\.txt$')
        self.assertNotEqual(name, self.feed.name)
        self.feed = self.site/name

    def test_refresh(self):
        self.marker.write_bytes(b'legacy')
        self.feed.write_bytes(b'obsolete')
        old = self.feed
        self.enable()
        self.assertFalse(old.exists())
        self.assertEqual(self.decode(), dict(v=1, events=[], floor=0, high=0))
        self.assertFalse(self.marker.exists())
        self.assertTrue(self.feed.stat().st_mode & 4)

    def test_manual_reenable_preserves_window(self):
        now = int(time.time())
        self.php("""
            $body=json_encode(['type'=>'message_created','message_id'=>'pending','conversation_id'=>'c']);
            relay_db()->exec("INSERT INTO events(id,payload,received) VALUES(8,'$body',%d);
                UPDATE feed_window SET floor=7; UPDATE state SET last_received=%d");
            relay_feed_refresh();
        """ % (now,now))
        self.assertEqual(self.php("echo (int)relay_health()['enabled'];"), '0')
        self.assertFalse(self.feed.exists())
        code = """
            require 'relay.php';
            hx_store(['enabled'=>true,'direct'=>false,'webhook_id'=>12,'secret'=>'secret',
                      'token'=>'test','base_url'=>'https://test.example/']);
            function curl_getinfo($ch,$key){return 200;}
            function curl_exec($ch){
                $hook=['id'=>12,'manageable'=>true,'url'=>'https://test.example/hostex_webhook.php',
                       'events'=>['reservation_created','reservation_updated','reservation_cancelled','message_created']];
                return json_encode(['error_code'=>200,'data'=>['webhooks'=>[$hook]]]);
            }
            relay_set_enabled(true);

        """
        subprocess.check_output(['php','-d','disable_functions=curl_exec,curl_getinfo','-r',code],
                                        cwd=self.site, env=self.env, text=True)
        health = json.loads(self.php('echo json_encode(relay_health());'))
        self.assertTrue(health['enabled'])
        self.assertNotEqual(health['marker'],self.feed.name)
        self.feed = self.site/health['marker']
        self.assertEqual(self.decode(), dict(v=1, floor=7, high=8, events=[
            dict(id=8, timestamp=now, type='message_created', message_id='pending', conversation_id='c')]))
        self.assertEqual(health['last_received'], now)

    def test_window(self):
        self.enable()
        self.php(r"""
            $q=relay_db();
            $q->exec('BEGIN');
            for($i=1;$i<=104;$i++) {
                $q->exec("INSERT INTO events(payload,received) VALUES('{\"type\":\"message_created\",\"message_id\":\"m$i\",\"conversation_id\":\"c\"}',".time().")");
            }
            $q->exec('UPDATE events SET payload=NULL WHERE id IN (4,70); UPDATE events SET received=0 WHERE id=1; COMMIT');
            relay_message(['message_id'=>'new','conversation_id'=>'c']);
        """)
        frame = self.decode()
        self.assertEqual((frame['floor'], frame['high']), (3, 105))
        self.assertEqual([e['id'] for e in frame['events']], [i for i in range(5,106) if i != 70])
        ts = int(self.php('echo relay_health()["last_received"];'))
        self.assertEqual(frame['events'][-1], dict(id=105, timestamp=ts, type='message_created',
                                                 message_id='new', conversation_id='c'))
        self.assertEqual(self.php("echo relay_db()->querySingle('SELECT count(*) FROM events');"), '100')
        self.php('relay_feed_refresh();')
        self.assertEqual(self.decode(),frame)

    def test_status_projection(self):
        self.enable()
        self.php("""
            foreach ([0,1,2] as $n) relay_enqueue(['type'=>'registration_changed','stay_code'=>'s',
                'reservation_code'=>'R-123','property_id'=>45,'check_in'=>'hidden',
                'hotel_id'=>1,'invitation_id'=>2,'expected'=>2,'registered'=>$n,'confirmed'=>null,'name'=>'Private']);
        """)
        events=self.decode()['events']
        self.assertEqual([e['stay_code'] for e in events],['s']*3)
        self.assertEqual([e['status'] for e in events],['pending','partial','complete'])
        for e in events:
            self.assertEqual(set(e),{'id','timestamp','type','stay_code','reservation_code','property_id','status'})
            self.assertEqual((e['reservation_code'],e['property_id']),('R-123',45))
        self.assertNotIn(b'Private',(Path(self.env['ARASHI_SECRET_DIR'])/'hostex/relay.sqlite').read_bytes())

    def test_legacy_registration_dedup(self):
        self.enable()
        self.php(r"""
            $event=['type'=>'registration_changed','invitation_id'=>2,'hotel_id'=>1,'stay_code'=>'s',
                'registered'=>1,'expected'=>2,'confirmed'=>null];
            $body=json_encode($event);$digest=hash('sha256',$body);
            relay_db()->exec("INSERT INTO events(digest,registration,payload,received) VALUES('$digest',2,'$body',strftime('%s','now'))");
            relay_feed_refresh();relay_enqueue($event);
        """)
        events=self.decode()['events']
        self.assertEqual(len(events),1)
        self.assertEqual(events[0]['stay_code'],'s')
        self.assertEqual(set(events[0]),{'id','timestamp','type','stay_code'})

    def test_registration_lookup_and_missing_mapping(self):
        self.enable()
        (self.site/'relay_identity.php').write_text('''<?php
            function relay_stay_identity(string $stay): ?array {
                return $stay==='mapped' ? ['reservation_code'=>'A567','property_id'=>932] : null;
            }''')
        self.php("""
            require 'invitations.php';
            $db=new SQLite3(':memory:');
            $db->exec("CREATE TABLE invitations(id,hotel_id,order_id,guest_count,source);
                INSERT INTO invitations VALUES(1,2,'mapped',3,'hostex'),(2,2,'missing',1,'hostex');
                CREATE TABLE bookings(invitation_id,guest_count,deleted_at);INSERT INTO bookings VALUES(1,2,NULL)");
            relay_registration(1);relay_registration(2);
            relay_enqueue(['type'=>'registration_changed','invitation_id'=>3,'stay_code'=>'bad','hotel_id'=>1,
                'registered'=>0,'expected'=>1,'property_id'=>'932','reservation_code'=>'A567']);
        """)
        first,second,third=self.decode()['events']
        self.assertEqual(first,dict(id=1,timestamp=first['timestamp'],type='registration_changed',
            stay_code='mapped',reservation_code='A567',property_id=932,status='partial'))
        for event in [second,third]:
            self.assertEqual(set(event),{'id','timestamp','type','stay_code'})

    def test_malformed_private_ids_fail_closed(self):
        self.enable()
        initial = self.feed.read_bytes()
        self.php("""
            $body=json_encode(['type'=>'message_created','conversation_id'=>['name'=>'private'],'message_id'=>'m']);
            relay_db()->exec("INSERT INTO events(payload,received) VALUES('$body',strftime('%s','now'))");
            try { relay_feed_refresh(); } catch (InvalidArgumentException) {}
        """)
        self.assertEqual(self.feed.read_bytes(),initial)

    def test_expiry_keeps_floor(self):
        self.enable()
        self.php("relay_message(['message_id'=>'m','conversation_id'=>'c']);"
                 "relay_db()->exec('UPDATE events SET received='.(time()-604900));relay_feed_refresh();")
        self.assertEqual(self.decode(), dict(v=1, floor=1, high=1, events=[]))
        self.php("relay_message(['message_id'=>'m','conversation_id'=>'c']);"
                 "relay_db()->exec('UPDATE events SET received='.(time()-604700));relay_feed_refresh();")
        self.assertEqual([e['id'] for e in self.decode()['events']],[2])

    def test_disable(self):
        self.enable()
        self.assertTrue(self.feed.exists())
        self.php('relay_set_enabled(false); relay_feed_refresh();')
        self.assertFalse(self.feed.exists())
        self.assertFalse(self.marker.exists())
    def test_retry_and_static_cache(self):
        self.enable()
        self.php('relay_feed_refresh();')
        initial = self.feed.read_bytes()
        self.php('relay_feed_refresh();')
        self.assertEqual(self.feed.read_bytes(), initial)
        self.feed.write_bytes(initial[:-4]+b'AAAA')
        self.php('relay_feed_refresh();')
        self.assertEqual(self.decode()['events'], [])
        self.assertNotEqual(len(initial), self.feed.stat().st_size)
        self.assertFalse(list(self.site.glob('.feed-*')))
    def test_parallel_rotation_and_disable(self):
        self.enable()
        def race(action):
            cmd = ['php', '-r', "require 'relay.php';for($i=0;$i<30;$i++){relay_feed_refresh();usleep(1000);}"]
            with subprocess.Popen(cmd, cwd=self.site, env=self.env) as worker:
                result = self.php(action)
                self.assertEqual(worker.wait(timeout=10), 0)
                return result
        new = race("relay_rotate_url();echo relay_health()['marker'];")
        self.assertFalse(self.feed.exists())
        self.feed = self.site/new
        self.assertEqual(self.decode()['high'], 0)
        race('relay_set_enabled(false);')
        self.assertFalse(self.feed.exists())

if __name__ == '__main__':
    unittest.main()