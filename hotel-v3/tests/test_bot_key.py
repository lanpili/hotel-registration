import tempfile, subprocess, unittest, shutil, os, json
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class BotKey(unittest.TestCase):
    def test_scopes(self):
        self.assertTrue((ROOT/'bot_key.php').is_file())
        with tempfile.TemporaryDirectory() as tmp:
            site=Path(tmp)/'site';site.mkdir()
            for f in ROOT.glob('*.php'):shutil.copy(f,site)
            shutil.copytree(ROOT/'api',site/'api')
            keys=Path(tmp)/'keys';keys.mkdir(mode=0o700)
            def php(body):return subprocess.check_output(['php','-d','session.save_path='+tmp,'-r',"$_SERVER['HTTPS']='on';"+body],env=dict(os.environ,ARASHI_SECRET_DIR=str(keys)),cwd=site,text=True)
            begin="require 'app.php';require_once 'integration.php';require_once 'bot_key.php';"
            setup=begin+"require_once 'relay.php';require_once 'key_display.php';"
            deny="try{relay_rotate_url();}catch(RuntimeException){echo 'disabled';}"
            self.assertEqual(php(setup+deny),'disabled')
            seed='relay-'+'a'*48+'.txt'
            php(setup+f"relay_db(true)->exec(\"UPDATE state SET marker='{seed}'\");")
            token='b'*64
            state=keys/'bot-v1.json'
            import hashlib
            for scopes in (None, [], ['read']):
                grant=dict(hash=hashlib.sha256(token.encode()).hexdigest())
                if scopes is not None: grant['scopes']=scopes
                state.write_text(json.dumps(grant))
                self.assertEqual(php(setup+"echo (int)relay_health()['enabled'];"+deny),'0disabled')
                php(setup+"relay_feed_refresh(true);")
                self.assertFalse(list(site.glob('events-*.txt')))
            grant['scopes']=['read','relay']
            state.write_text(json.dumps(grant))
            old=site/seed.replace('relay-', 'events-')
            old.write_bytes(b'legacy')
            (site/seed).write_text('old')
            php(setup+"relay_message(['conversation_id'=>'c','message_id'=>'m']);relay_feed_refresh();")
            self.assertEqual(old.read_bytes(),b'legacy')
            self.assertEqual(php(setup+"echo (int)relay_health()['enabled'];"),'0')
            worker="""
                function curl_getinfo($ch,$key){return 200;}
                function curl_exec($ch){
                    $hook=['id'=>12,'manageable'=>true,'url'=>'https://test.example/hostex_webhook.php',
                           'events'=>['reservation_created','reservation_updated','reservation_cancelled','message_created']];
                    return json_encode(['error_code'=>200,'data'=>['webhooks'=>[$hook]]]);
                }
                relay_feed_refresh(true);
            """
            for enabled,hook in [('false',12),('true',13),('true',12)]:
                config="hx_store(['enabled'=>%s,'direct'=>false,'webhook_id'=>%d,'secret'=>'secret','token'=>'test','base_url'=>'https://test.example/']);"%(enabled,hook)
                subprocess.run(['php','-d','disable_functions=curl_exec,curl_getinfo','-r',"require 'relay.php';"+config+worker],
                               env=dict(os.environ,ARASHI_SECRET_DIR=str(keys)),cwd=site,check=True)
                if enabled=='false' or hook!=12:
                    self.assertTrue(state.exists())
                    self.assertEqual(php(setup+"echo (int)relay_health()['migration_pending'];"),'1')
                    self.assertFalse(list(site.glob('events-*.txt')))
            health=json.loads(php(setup+"echo json_encode(relay_health());"))
            self.assertTrue(health['enabled'])
            self.assertFalse((site/seed).exists())
            self.assertFalse(old.exists())
            self.assertFalse(state.exists())
            frame=json.loads((site/health['marker']).read_text())
            self.assertEqual(frame,dict(v=1,floor=0,high=1,events=[dict(id=1,type='message_created',
                conversation_id='c',message_id='m',timestamp=health['last_received'])]))
            php(setup+"hx_store(['enabled'=>false,'direct'=>false]);relay_set_enabled(false);relay_feed_refresh(true);")
            self.assertEqual(php(setup+deny),'disabled')
