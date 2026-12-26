import hashlib, json, subprocess, tempfile
from pathlib import Path
from urllib.request import Request, urlopen
from urllib.error import HTTPError
from urllib.parse import urlencode
import test_guest


class KeyDisplay(test_guest.Site):
    def setUp(self):
        super().setUp()
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.secret = Path(tmp.name)
        self.setup = "putenv('ARASHI_SECRET_DIR=" + tmp.name + "');"
        self.plain = 'X' * 48
        self.db.execute("INSERT INTO integration_tokens(id,token_hash,hotel_ids,created_at) VALUES(1,?,'[1]','')",
                        (hashlib.sha256(self.plain.encode()).hexdigest(),))
        self.db.commit()
        self.assertTrue((self.root/'key_display.php').exists(), 'missing encrypted storage')
        self.php("key_save('read',1,'" + self.plain + "');")

    def php(self, code):
        return subprocess.check_output(['php','-d','session.save_path='+str(self.root),'-r',
            self.setup + "require 'app.php';require_once 'key_display.php';" + code], cwd=self.root, text=True)

    def test_storage(self):
        check = "echo (int)key_available('read','1');"
        self.assertEqual(self.php(check), '1')
        for f in self.secret.rglob('*'):
            if f.is_file():
                self.assertNotIn(self.plain.encode(), f.read_bytes())
                self.assertEqual(f.stat().st_mode & 0o077, 0)
        self.php("key_save('read',1,'" + 'Z'*48 + "');")
        self.assertEqual(self.php(check), '0')
        self.php("key_save('read',1,'" + self.plain + "');key_forget('read',1);")
        self.assertEqual(self.php(check), '0')

    def test_fail_closed(self):
        check = "echo (int)key_available('read',1);"
        box = self.secret/'key-display'/'read-1'
        data = box.read_bytes()
        box.write_bytes(data[:-1] + bytes([data[-1] ^ 1]))
        self.assertEqual(self.php(check), '0')
        box.write_bytes(data)
        self.assertEqual(self.php(check), '1')
        (self.secret/'key-display'/'master').unlink()
        self.assertEqual(self.php(check), '0')
        self.assertEqual(self.php("putenv('ARASHI_SECRET_DIR='.__DIR__);try {key_save('bot',1,'demo');} catch(Throwable) {echo 'closed';}"), 'closed')

    def test_reveal(self):
        self.assertTrue((self.root/'key_reveal.php').exists(), 'missing endpoint')
        (self.root/'secure.php').write_text("<?php " + self.setup + "$_SERVER['HTTPS']='on';require 'key_reveal.php';")
        sid, csrf = self.php("""
            $hash=password_hash('Demo123',PASSWORD_DEFAULT);
            query('INSERT INTO admins(username,password_hash) VALUES(:name,:hash)', ['name'=>'demo','hash'=>$hash]);
            $_SESSION['admin_id']=$db->lastInsertRowID();$_SESSION['auth_stamp']=$hash;
            echo session_id().' '.$_SESSION['csrf'];
        """).split()
        def check(status, expected=None, path='secure.php', cookie=sid, get=False, **changes):
            fields=dict(kind='read', id='1', password='Demo123', csrf=csrf)
            fields.update(changes)
            req=Request(self.url+path, None if get else urlencode(fields).encode(), {'Cookie':'hotel_v3='+cookie})
            try:
                res=urlopen(req,timeout=5)
            except HTTPError as err:
                res=err
            with res:
                self.assertEqual(res.status,status)
                self.assertIn('no-store',res.headers['Cache-Control'])
                self.assertEqual(json.load(res),dict(ok=True,token=expected) if expected else dict(ok=False))
        check(403,path='key_reveal.php')
        check(405,get=True)
        check(403,cookie='')
        check(403,csrf='wrong')
        check(200,self.plain)
        # Synthetic verifier isolates the endpoint from bot provisioning.
        (self.root/'bot_key.php').write_text("<?php function bot_hash():string {return hash('sha256','demo-bot');}")
        self.php("key_save('bot',1,'demo-bot');")
        self.assertEqual(self.php("echo (int)key_available('bot','1');"), '1')
        check(200,'demo-bot',kind='bot')
        check(400,kind='bot',id='2')
        self.php("key_save('bot',1,'stale');")
        check(404,kind='bot')
        self.php("key_forget('bot',1);")
        check(404,kind='bot')
        self.db.executescript("UPDATE integration_tokens SET revoked_at='now';")
        check(404)
        for _ in range(5):
            check(403,password='wrong')
        check(429)