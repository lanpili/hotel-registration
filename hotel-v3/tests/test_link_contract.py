"""Isolated routing and notification contracts, independent of token generation."""
import json, shutil, subprocess, tempfile, unittest
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]

class LinkContract(unittest.TestCase):
    def setUp(self):
        t=tempfile.TemporaryDirectory()
        self.addCleanup(t.cleanup)
        self.site=Path(t.name)
        for f in ROOT.glob('*.php'):
            shutil.copy(f,self.site)
        shutil.copytree(ROOT/'api',self.site/'api')
        (self.site/'invitations.php').write_text("""<?php
function invitation_resolve(string $token):?array {
    return $token==='0123456789abcdef'?['hotel_id'=>2,'id'=>42]:null;
}
function invitation_progress(int $id):int{return 2;}
function invitation_watch_changes(SQLite3 $db):void{}
""")
        self.php("""require 'app.php';
$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('First','one','one',''),('Second','two','two','');
INSERT INTO settings VALUES('default_hotel_id','1'),('integration_webhook','1'),('integration_api','1')");
query("INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,read_names) VALUES(:h,'[2]','',1)",['h'=>hash('sha256',str_repeat('x',42))]);""")

    def php(self,body):
        result=subprocess.run(['php','-d','session.save_path='+str(self.site),'-r',body],cwd=self.site,capture_output=True,text=True)
        self.assertEqual((result.returncode,result.stderr),(0,''))
        return result.stdout

    def test_routing(self):
        for params,expect in [('','one'),('hotel=two','two'),('r=0123456789abcdef','two'),('r=0123456789abcdef&hotel=one',None),('r=&hotel=one',None),('r[]=bad',None),('r=bad',None),('r=bad&hotel_id=1',None)]:
            with self.subTest(params=params):
                s=self.php("$_SERVER['SCRIPT_NAME']='/directory/index.php';parse_str('"+params+"',$_GET);register_shutdown_function(function(){echo '|'.http_response_code();});require 'app.php';echo current_hotel()['slug'];")
                if expect:self.assertEqual(s.split('|')[0],expect)
                else:self.assertTrue(s.endswith('|410'),s[:120])

    def test_bound_notification(self):
        payload=self.php("""require 'app.php';require 'integration.php';
$db->exec('DROP TABLE IF EXISTS invitations;CREATE TABLE invitations(id INTEGER PRIMARY KEY,hotel_id INTEGER,source TEXT,order_id TEXT,arrival TEXT,departure TEXT,guest_count INTEGER,status TEXT,expires_at INTEGER)');
if(!$db->querySingle("SELECT count(*) FROM pragma_table_info('bookings') WHERE name='invitation_id'"))$db->exec('ALTER TABLE bookings ADD COLUMN invitation_id INTEGER');
$db->exec("INSERT INTO invitations VALUES(42,2,'demo','order-private','2030-04-01','2030-04-05',4,'active',strftime('%s','now')+3600);
INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at,invitation_id) VALUES('Example',2,'2030-04-02T15:00','2030-04-05T10:00',2,'2030-01-01T00:00:00+09:00',42)");
integration_emit('registration.created',1);echo $db->querySingle('SELECT payload FROM integration_outbox');""")
        self.assertNotIn('order-private',payload)
        self.assertNotIn('0123456789abcdef',payload)
        self.assertEqual(json.loads(payload)['data']['invitation'],dict(id=42,dates_changed=True,registered=2,expected=4))
        request="$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_AUTHORIZATION']='Bearer '.str_repeat('x',42);$_SERVER['QUERY_STRING']='registration_id=Example';parse_str($_SERVER['QUERY_STRING'],$_GET);require 'api/v1/registrations.php';"
        data=json.loads(self.php(request))
        self.assertEqual(data['data'][0]['invitation'],dict(id=42,dates_changed=True,registered=2,expected=4,source='demo',order_id='order-private',status='active'))
        self.assertEqual(data['data'][0]['arrival_at'],'2030-04-02T15:00:00+09:00')
        self.assertEqual(data['data'][0]['departure_at'],'2030-04-05T10:00:00+09:00')
        self.php("require 'app.php'; $db->exec('UPDATE invitations SET expires_at='.time());")
        self.assertEqual(json.loads(self.php(request))['data'][0]['invitation']['status'],'expired')
        self.php("require 'app.php'; $db->exec(\"UPDATE invitations SET status='cancelled'\");")
        self.assertEqual(json.loads(self.php(request))['data'][0]['invitation']['status'],'cancelled')

    def test_expired_post_is_json_no_fallback(self):
        for lang in ('zh','zh-TW','ko','ja','en'):
            output=self.php("$_SERVER['SCRIPT_NAME']='/nested/submit.php';$_POST=['r'=>'invalid','hotel'=>'one','lang'=>'"+lang+"'];require 'app.php';echo 'unsafe';")
            self.assertFalse(json.loads(output)['ok'])
            self.assertNotIn('invalid',output)
