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
    assert post(2,'wrong').count('value="integration_delete_token"')==1
    post(1)
    assert state()=='22'
    assert 'value="integration_delete_token"' not in post(2)
    assert state()=='11'
    assert 'value="integration_delete_token"' in post(1,action='integration_revoke')
    post(1)
    assert state()=='00'
    print('Token deletion, active protection, CSRF and throttling cleanup OK')
