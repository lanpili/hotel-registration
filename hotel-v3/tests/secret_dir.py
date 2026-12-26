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
        run("$_SERVER['DOCUMENT_ROOT']=dirname(__DIR__); integration_secret_dir(true);")
        dirs = list(home.glob('.arashi-*'))
        assert len(dirs) == 1 and dirs[0].is_dir()
        env['EXPECTED_DIR'] = str(dirs[0])
        run("if(integration_secret_dir()!==getenv('EXPECTED_DIR'))exit(1);")
        env['ARASHI_SECRET_DIR']=str(app)
        run("try{integration_secret_dir(true);exit(1);}catch(RuntimeException $e){}")
        explicit=home/'explicit'
        explicit.mkdir()
        env['ARASHI_SECRET_DIR']=str(explicit)
        run("if(integration_secret_dir()!==getenv('ARASHI_SECRET_DIR'))exit(1);")
        print('Hostex web/CLI directory, public directory rejection and explicit override OK')

if __name__=='__main__':
    check()
