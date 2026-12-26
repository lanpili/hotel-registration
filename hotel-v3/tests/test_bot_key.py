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
            token=php(begin+"""$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('Demo','one','one','');INSERT OR REPLACE INTO settings(key,value) VALUES('integration_api','0')");echo bot_change('bot_issue',['read']);""")
            self.assertEqual(len(token),64)
            self.assertEqual(php(begin+"try{bot_change('bot_issue',['read']);}catch(Throwable){echo 'blocked';}"),'blocked')
            def get(h):return json.loads(php("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_AUTHORIZATION']='Bearer "+token+"';$_GET=['check_in'=>'2027-01-01','hotel_id'=>'"+str(h)+"'];require 'api/v1/registrations.php';"))
            self.assertTrue(get(1)['success'])
            state=keys/'bot-v1.json'
            previous=json.loads(state.read_text());previous.pop('direct_scope',None)
            state.write_text(json.dumps(previous))
            self.assertFalse(get(1)['success']) # upgrades must not enable a disabled API
            php(begin+"bot_change('bot_save',['read']);")
            self.assertTrue(get(1)['success'])
            php(begin+"""$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('New','two','two','')");""")
            self.assertTrue(get(2)['success'])
            scope="foreach(['read','relay','attendance'] as $s)echo (int)bot_allowed('"+token+"',$s);"
            self.assertEqual(php(begin+scope),'100')
            self.assertEqual(php(begin+"bot_change('bot_save',['relay']);"+scope),'010')
            self.assertFalse(get(1)['success'])
            self.assertEqual(php(begin+"require_once 'key_display.php';echo key_verified('bot','1');"),token)
            php(begin+"require_once 'relay.php';relay_db(true)->exec(\"UPDATE state SET marker='relay-test.txt'\");")
            render=begin+"require 'relay_panel.php';$lang='en';relay_key_panel(true);"
            html=php(render)
            self.assertIn('data-key-kind="bot"',html)
            self.assertIn('Notification token',html)
            self.assertNotIn(token,html)
            header="$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_AUTHORIZATION']='Bearer "+token+"';"
            self.assertEqual(json.loads(php(header+"require 'relay_api.php';")),{'events':[]})
            routed="$_GET=['route'=>'relay'];require 'api/v1/registrations.php';"
            forwarded=header.replace('HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION')+"$_SERVER['HTTP_AUTHORIZATION']='';"
            self.assertEqual(json.loads(php(forwarded+routed)),{'events':[]})
            php(begin+"bot_change('bot_save',['read']);")
            self.assertFalse(json.loads(php(header+routed))['ok'])
            php(begin+"bot_change('bot_save',[]);")
            self.assertNotIn('data-key-kind="bot"',php(render))
            self.assertFalse(json.loads(php(header+"require 'relay_api.php';"))['ok'])

            self.assertEqual(php(begin+"bot_change('bot_revoke',[]);"+scope),'000')