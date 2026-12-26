import pathlib, shutil, subprocess, tempfile

with tempfile.TemporaryDirectory() as tmp:
    for file in pathlib.Path(__file__).resolve().parents[1].glob('*.php'):
        shutil.copy(file,tmp)
    def php(script):
        return subprocess.check_output(['php','-d','session.save_path='+tmp,'-r',
            "session_id('tokencheck');"+script],cwd=tmp).decode()
    php("""require 'app.php';
        $db->exec("INSERT INTO admins VALUES(1,'demo','sample');
        INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,revoked_at)
        VALUES('demo1','[1]','',NULL),('demo2','[2]','','2027-01-01');
        INSERT INTO integration_rate VALUES('1',1,1),('2',1,1)");
        $_SESSION=['admin_id'=>1,'auth_stamp'=>'sample','csrf'=>'demo'];""")
    def post(n,csrf='demo',action='integration_delete_token'):
        return php("""$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';
            $_GET=['view'=>'integration'];$_POST=['action'=>'%s','token_id'=>'%s','csrf'=>'%s'];
            require 'admin.php';"""%(action,n,csrf))
    def state():
        return php("""require 'app.php';echo $db->querySingle('SELECT count(*) FROM integration_tokens'),
            $db->querySingle('SELECT count(*) FROM integration_rate');""")
    # Retired admin actions must not mutate credentials used by invitation_api.php.
    for action in ('integration_revoke','integration_delete_token'):
        for csrf in ('wrong','demo'):
            page=post(1 if action=='integration_revoke' else 2,csrf,action)
            assert 'id="legacy-read-keys"' not in page
            assert state()=='22'
            assert php("require 'app.php';echo $db->querySingle('SELECT id FROM integration_tokens WHERE revoked_at IS NULL');")=='1'
    php("""require 'app.php';
        $hash=hash('sha256',str_repeat('a',48));
        $db->exec("INSERT OR REPLACE INTO settings VALUES('integration_api','1');
            UPDATE integration_tokens SET token_hash='$hash' WHERE id=1;
            INSERT INTO integration_tokens(token_hash,hotel_ids,created_at) VALUES('other','[1]','')");""")
    def lookup():
        return php("""$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';
            $_SERVER['HTTP_AUTHORIZATION']='Bearer '.str_repeat('a',48);
            $_GET=['hotel_id'=>'1','source'=>'demo','order_id'=>'missing'];
            require 'invitation_api.php';""")
    def revoke(https):
        php("""$_SERVER['HTTPS']='%s';$_SERVER['REQUEST_METHOD']='POST';
            $_POST=['action'=>'revoke_invitation_credential','credential_id'=>'1','confirm'=>'1','csrf'=>'demo'];
            require 'admin.php';"""%https)
    assert 'not_found' in lookup()
    revoke('off')
    assert 'not_found' in lookup()
    revoke('on')
    assert 'unauthorized' in lookup()
    assert state()=='32'
    assert php("require 'app.php';echo $db->querySingle('SELECT group_concat(id) FROM integration_tokens WHERE revoked_at IS NULL');")=='3'
    print('Invitation revocation denies the selected Bearer only and retains counters')
