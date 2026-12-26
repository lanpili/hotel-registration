"""PHP producer -> Python receiver, synthetic installation without Sodium."""
import os, json, shutil, subprocess, tempfile, unittest
from pathlib import Path
from unittest.mock import patch
from test_relay_client import r

ROOT=Path(__file__).resolve().parents[1]

class FeedInterop(unittest.TestCase):
    def test_full_roundtrip(self):
        with tempfile.TemporaryDirectory() as tmp:
            site=Path(tmp)/'site';site.mkdir()
            home=Path(tmp)/'receiver';home.mkdir(mode=0o700)
            secrets=Path(tmp)/'private';secrets.mkdir(mode=0o700)
            for file in ROOT.glob('*.php'):shutil.copy(file,site)
            def php(body):
                return subprocess.check_output(['php','-r',"require_once 'relay.php';"+body],cwd=site,
                    env=dict(os.environ,ARASHI_SECRET_DIR=str(secrets)),timeout=12).decode()
            php("""$q=relay_db(true);$marker='events-'.bin2hex(random_bytes(24)).'.txt';
                $q->exec("UPDATE state SET marker='$marker'");
                relay_message(['message_id'=>'synthetic-m','conversation_id'=>'synthetic-c']);
                relay_enqueue(['type'=>'registration_changed','stay_code'=>'synthetic-stay','hotel_id'=>1,'invitation_id'=>5,'reservation_code'=>'R-2','property_id'=>52,'expected'=>3,'registered'=>1,'status'=>'partial']);
                relay_feed_refresh();""")
            f,=site.glob('events-*.txt')
            data=json.loads(f.read_bytes());m,reg=data['events']
            self.assertEqual(set(m),{'type','timestamp','id','conversation_id','message_id'})
            self.assertEqual(set(reg),{'type','timestamp','id','stay_code','reservation_code','property_id','status'})
            self.assertEqual((reg['stay_code'],reg['reservation_code'],reg['property_id'],reg['status']),('synthetic-stay','R-2',52,'partial'))
            cfg=home/'config.json'
            cfg.write_text(json.dumps(dict(url='https://example.invalid/hotel/'+f.name)));cfg.chmod(0o600)
            api=r.Relay(cfg);queue=r.Queue(home)
            with patch('http.client.HTTPSConnection') as transport:
                conn=transport.return_value
                response=conn.getresponse.return_value
                response.status=200
                response.read.side_effect=lambda *args:f.read_bytes()
                response.getheader.return_value=None
                for _ in range(2):r.Poller(queue,api).tick(0)
                self.assertEqual(conn.request.call_count,2)
                for call in conn.request.call_args_list:
                    self.assertEqual(call.args[:2],('GET','/hotel/'+f.name))
                    self.assertNotIn('Authorization',call.kwargs.get('headers',{}))
                    self.assertNotIn("bot_key",str(call))
            self.assertEqual([v['type'] for v in queue.pending()],['message_created','registration_changed'])
            php('relay_rotate_url();')
            self.assertFalse(f.exists())
            after,=site.glob('events-*.txt')
            self.assertEqual(json.loads(after.read_bytes())['events'],data['events'])
