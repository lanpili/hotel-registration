"""Run directly with python3 or via pytest. All outbound calls are intercepted."""
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]


def run_php(script):
    with tempfile.TemporaryDirectory() as private:
        subprocess.run(['php', '-d', 'disable_functions=curl_exec,gethostbynamel,curl_getinfo,curl_setopt_array', '-r', r'''
        function curl_setopt_array($ch,$options){$GLOBALS['options']=$options;return true;}
        function curl_getinfo($ch,$key){return $key===CURLINFO_EFFECTIVE_URL?$GLOBALS['options'][CURLOPT_URL]:200;}
        $_SERVER['HTTPS']='on';
        function check($ok){if(!$ok)throw new Exception('check failed');}
        function rejects($fn){try{$fn();}catch(RuntimeException $e){return;}throw new Exception('expected rejection');}
        function hotels(){return [['id'=>1,'name'=>'One','active'=>1],['id'=>2,'name'=>'Two','active'=>0]];}
        function e($s){return htmlspecialchars((string)$s);}
        function csrf_field(){return '<input name="csrf">';}
        function gethostbynamel($host){return [$host==='bad.example'?'10.0.0.1':'8.8.8.8'];}
        require 'integration.php';require 'hostex.php';require_once 'hostex_panel.php';
        ''' + script], cwd=ROOT, env=dict(os.environ, ARASHI_SECRET_DIR=private), check=True)


def test_private_config():
    run_php(r'''
    check(hx_config()['enabled']===false);
    foreach(['http://good.example','https://bad.example','https://user@good.example','https://good.example/../','https://127.0.0.1','https://good.example/?foo'] as $url)
        rejects(fn()=>hx_base_url($url));
    check(hx_base_url('https://good.example/sub')==='https://good.example/sub/');
    $c=hx_config();$c['token']='test-credential';$c['secret']='test-secret';
    hx_store($c);check(hx_config()===$c);
    $file=getenv('ARASHI_SECRET_DIR').'/hostex/config.enc';$raw=file_get_contents($file);
    check(!str_contains($raw,$c['token'])&&!str_contains($raw,$c['secret'])&&(fileperms($file)&0777)===0600);
    file_put_contents($file,$raw.'!');rejects(fn()=>hx_config());
    ''')


def test_admin():
    run_php(r'''
    $calls=[];$fail=false;
    function curl_exec($ch){
        global $calls,$fail;
        $url=curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);$calls[]=$url;
        check(str_starts_with($url,'https://api.hostex.io/v3/'));
        $data=str_contains($url,'properties')?['total'=>1,'properties'=>[['id'=>78,'title'=>'<Sun>']]]:['id'=>47,'secret_token'=>'once-only'];
        return json_encode(['error_code'=>$fail?401:200,'data'=>$data]);
    }
    $_POST=['token'=>'abc-test-key','base_url'=>'https://good.example'];
    hostex_admin('hostex_test');check(count($calls)===1&&str_contains($calls[0],'/properties?')&&!hx_config()['token']);
    hostex_admin('hostex_save');check(!hx_config()['enabled']);
    foreach(['https://bad.example','/properties','../reservations'] as $path)rejects(fn()=>hx_api('GET',$path));
    foreach([[78=>2],[80=>1],[78=>'1x']] as $map){$_POST=['mapping'=>$map];rejects(fn()=>hostex_admin('hostex_map'));}
    $_POST=['mapping'=>[78=>'1']];hostex_admin('hostex_map');
    hostex_admin('hostex_enable');$c=hx_config();check($c['enabled']&&$c['secret']==='once-only'&&$c['mapping']===[78=>1]);
    check(str_ends_with(end($calls),'/webhooks'));rejects(fn()=>hostex_admin('hostex_enable'));
    check($options[CURLOPT_CUSTOMREQUEST]==='POST'&&json_decode($options[CURLOPT_POSTFIELDS],true)['url']==='https://good.example/hostex_webhook.php');
    foreach(['GET','PATCH'] as $method){
        hx_api($method,'reservations/ABC%3A123/custom_fields');check($options[CURLOPT_CUSTOMREQUEST]===$method);
        rejects(fn()=>hx_api($method,'reservations/%2e%2e/custom_fields'));
    }
    foreach(['ja','zh','en'] as $lang){ob_start();hostex_panel();$html=ob_get_clean();check(str_contains($html,'&lt;Sun&gt;')&&!str_contains($html,'abc-test-key')&&!str_contains($html,'once-only'));}
    $fail=true;rejects(fn()=>hostex_admin('hostex_disable'));check(!hx_config()['enabled']&&hx_config()['webhook_id']===47);
    $fail=false;hostex_admin('hostex_disable');check(str_ends_with(end($calls),'/webhooks/47')&&!hx_config()['secret']);
    ''')


if __name__ == '__main__':
    test_private_config()
    test_admin()
