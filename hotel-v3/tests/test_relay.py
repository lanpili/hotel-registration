import json, socket, time, http.client, unittest
import os, shutil, subprocess, tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

def test_relay():
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)/'site'
        site.mkdir()
        shutil.copytree(ROOT/'api',site/'api')
        (Path(tmp)/'private').mkdir(mode=0o700)
        for path in ROOT.glob('*.php'):
            shutil.copy(path, site)
        env = dict(os.environ, ARASHI_SECRET_DIR=tmp+'/private')
        common = r"""
        function ok($x){if(!$x) throw new Exception('assertion failed');}
        require 'integration.php';require 'hostex.php';
        if(is_file('relay.php'))require 'relay.php';
        ok(function_exists('relay_health'));
        $hook=['id'=>12,'manageable'=>true,'url'=>'https://test.example/hostex_webhook.php',
            'events'=>['reservation_created','reservation_updated','reservation_cancelled','review_created']];
        hx_store(['enabled'=>true,'direct'=>false,'webhook_id'=>12,'secret'=>'secret','token'=>'test','base_url'=>'https://test.example/']);
        function curl_setopt_array($ch,$options){$GLOBALS['opts']=$options;return true;}
        function curl_getinfo($ch,$key){return 200;}
        function curl_exec($ch){
            global $hook,$opts,$calls;
            $method=$opts[CURLOPT_CUSTOMREQUEST];$calls[]=$method;
            ok($opts[CURLOPT_URL]==='https://api.hostex.io/v3/webhooks'.($method==='GET'?'':'/12'));
            if($method==='GET')$data=['webhooks'=>[$hook]];
            else {
                $p=json_decode($opts[CURLOPT_POSTFIELDS],true);
                ok(array_keys($p)===['events']);
                if(empty($GLOBALS['ignore']))$hook['events']=$p['events'];
                $data=[];
            }
            return json_encode(['error_code'=>200,'data'=>$data]);
        }
        $original=$hook;
        """
        before=common+r"""
        ok(!relay_health()['enabled']);
        foreach ([['manageable'=>false],['id'=>13],['url'=>'https://test.example/other']] as $bad) {
            $hook=$bad+$original;$calls=[];
            try {relay_set_enabled(true);ok(false);} catch(RuntimeException) {}
            ok($calls===['GET'] && !relay_health()['enabled']);
        }
        $hook=$original;$ignore=true;
        try {relay_set_enabled(true);ok(false);} catch(RuntimeException) {}
        ok(!relay_health()['enabled']);
        $ignore=false;$calls=[];
        relay_set_enabled(true);
        ok($calls===['GET','PATCH','GET'] && $hook['events']===[...$original['events'],'message_created']);
        $h=relay_health();
        ok($h['enabled'] && preg_match('/^events-[a-f0-9]{48}\.txt$/D',$h['marker']));
        relay_set_enabled(true);ok(relay_health()===$h);
        $feed=$h['marker'];$old=file_get_contents($feed);
        ok(json_decode($old,true)===['v'=>1,'floor'=>0,'high'=>0,'events'=>[]]);
        $msg=['conversation_id'=>'0-123','message_id'=>'1-234','extra'=>'NEVER_STORE'];
        relay_message($msg);relay_message($msg);
        ok($old!==file_get_contents($feed));
        ok(!str_contains(file_get_contents(hx_dir(false).'/relay.sqlite'),'NEVER_STORE'));
        require 'invitations.php';
        $db=new SQLite3(':memory:');
        $db->exec("CREATE TABLE invitations(id,hotel_id,order_id,guest_count,source);INSERT INTO invitations VALUES(1,2,'stay',3,'hostex');
            CREATE TABLE bookings(invitation_id,guest_count,deleted_at);INSERT INTO bookings VALUES(1,2,NULL)");
        relay_registration(1);relay_registration(1);
        ok(relay_db()->querySingle('SELECT count(*) FROM events')===2);
        $db->exec('UPDATE bookings SET guest_count=1');relay_registration(1);
        $db->exec('UPDATE bookings SET guest_count=2');relay_registration(1);
        ok(relay_db()->querySingle('SELECT count(*) FROM events')===4);
        """
        after=common+r"""
        $hook['events'][]='message_created';$h=relay_health();
        ok($h['last_received'] && !isset($h['pending']));
        ok(relay_db()->querySingle('SELECT count(*) FROM events')===5);
        relay_set_enabled(false);
        ok(!relay_health()['enabled'] && !file_exists($h['marker']) && $hook===$original);
        """
        (site/'router.php').write_text("<?php if(!isset($_GET['plain'])) $_SERVER['HTTPS']='on'; return false;")
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            port=sock.getsockname()[1]
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','router.php'],cwd=site,env=env,stderr=subprocess.DEVNULL)
        try:
            subprocess.check_output(['php','-d','disable_functions=curl_exec,curl_getinfo,curl_setopt_array','-r',before],cwd=site,env=env,text=True)
            def request(status,body=None,auth='obsolete',path='/relay_api.php'):
                conn=http.client.HTTPConnection('127.0.0.1',port,timeout=5)
                headers={'Authorization':'Bearer '+auth,'Content-Type':'application/json','Hostex-Webhook-Secret-Token':auth}
                conn.request('GET' if body is None else 'POST',path,None if body is None else json.dumps(body),headers)
                res=conn.getresponse(); raw=res.read(); conn.close()
                assert res.status==status,(res.status,status)
                if status==200: return json.loads(raw)
            for _ in range(50):
                try: request(410,auth='wrong');break
                except ConnectionRefusedError: time.sleep(.02)
            request(410,path='/relay_api.php?plain')
            request(410,{'ack':[1]})
            msg=dict(event='message_created',conversation_id='0-123',message_id='1-234')
            request(403,msg,'secret','/hostex_webhook.php?plain')
            request(403,msg,'bad','/hostex_webhook.php')
            request(200,msg,'secret','/hostex_webhook.php')
            msg['message_id']='other';request(200,msg,'secret','/hostex_webhook.php')
        finally:
            server.terminate();server.wait()
        subprocess.run(['php','-d','disable_functions=curl_exec,curl_getinfo,curl_setopt_array','-r',after],cwd=site,env=env,check=True)

        # Optional relay storage errors must not prevent the order worker running.
        (Path(tmp)/'private/hostex/relay.sqlite').write_bytes(b'not a database'*50)
        (Path(tmp)/'private/hostex/config.enc').unlink()
        worker=subprocess.run(['php','hostex_worker.php'],cwd=site,env=env,capture_output=True,text=True)
        assert worker.returncode==0 and not json.loads(worker.stdout)['enabled'],worker.stderr

class RelayHTTP(unittest.TestCase):
    def test_static_only(self):
        test_relay()

if __name__=='__main__': test_relay()