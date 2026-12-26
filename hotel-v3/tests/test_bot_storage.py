import os, tempfile, unittest, subprocess
import test_desk

class HostedBot(unittest.TestCase):
    setUp=test_desk.Desk.setUp
    php=test_desk.Desk.php
    def test_issue_without_sodium_or_links(self):
        with tempfile.TemporaryDirectory() as keys:
            disabled=','.join('sodium_crypto_aead_xchacha20poly1305_ietf_'+s for s in ['keygen','encrypt','decrypt'])+',link'
            def call(code,disabled_functions=disabled):
                return subprocess.check_output(['php','-d','disable_functions='+disabled_functions,'-d','session.save_path='+str(self.site),'-r',
                    "session_id('desk');$_SERVER['HTTPS']='on';"+code],cwd=self.site,text=True,env=dict(os.environ,ARASHI_SECRET_DIR=keys))
            call("$_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'demo','action'=>'bot_issue','scopes'=>['read']];require 'admin.php';")
            page=call("$_SERVER['REQUEST_METHOD']='GET';$_GET=['view'=>'integration'];require 'admin.php';")
            self.assertTrue('HOTEL / V4' in page)
            check="require 'app.php';require_once 'bot_key.php';require_once 'key_display.php';echo (int)key_available('bot',1);"
            self.assertEqual(call(check),'1')
            self.assertEqual(call(check,''),'1')
            self.assertEqual(call(check+"$t=key_verified('bot',1);echo (int)bot_allowed($t,'read'),(int)bot_allowed($t,'relay');bot_change('bot_revoke',[]);echo (int)bot_allowed($t,'read');"),'1100')
