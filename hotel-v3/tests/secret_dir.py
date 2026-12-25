import os, pathlib, shutil, subprocess, tempfile

def check():
    with tempfile.TemporaryDirectory() as d:
        home = pathlib.Path(d).resolve()
        app = home / 'www' / 'homepage' / 'arashi'
        app.mkdir(parents=True)
        shutil.copy(pathlib.Path(__file__).resolve().parents[1]/'integration.php',app)
        env = os.environ.copy()
        env.pop('ARASHI_SECRET_DIR',None)
        def run(code):
            subprocess.run(['php','-r',"require 'integration.php';"+code],cwd=app,env=env,check=True)
        for digit in ('1','2'):
            run("$_SERVER['DOCUMENT_ROOT']=dirname(__DIR__);integration_save_secret(str_repeat('"+digit+"',64));")
            run("if(integration_secret()!==str_repeat('"+digit+"',64))exit(1);")
        assert not list((home/'www').rglob('arashi.key'))
        env['ARASHI_SECRET_DIR']=str(app)
        run("try{integration_save_secret(str_repeat('3',64));exit(1);}catch(RuntimeException $e){}")
        explicit=home/'explicit'
        explicit.mkdir()
        env['ARASHI_SECRET_DIR']=str(explicit)
        run("integration_save_secret(str_repeat('4',64));")
        assert (explicit/'arashi.key').read_text()=='4'*64
        print('Web to CLI, rotation, public directory rejection and explicit override OK')

if __name__=='__main__':
    check()
