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
        function curl_getinfo($ch,$key){return $key===CURLINFO_EFFECTIVE_URL?$GLOBALS['options'][CURLOPT_URL]:($GLOBALS['status']??200);}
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
    check(hx_config()['enabled']===false && (hx_config()['direct']??null)===false);
    $legacy=hx_config();unset($legacy['direct']);hx_store($legacy);
    check(hx_config()['direct']===false);
    function curl_exec($ch){throw new Exception('unexpected request');}
    $direct=hx_config();$direct['direct']=true;$direct['token']='mock';hx_store($direct);
    foreach(['PATCH'=>'reservations/A/custom_fields','POST'=>'webhooks','DELETE'=>'webhooks/1'] as $method=>$path)
        rejects(fn()=>hx_api($method,$path));
    hx_store($legacy);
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


def test_retired_direct():
    run_php(r'''
    $calls=[];
    function curl_exec($ch){
        global $calls,$options;$calls[]=$options[CURLOPT_CUSTOMREQUEST];
        return '{"error_code":200,"data":{"id":47,"secret_token":"mock-secret"}}';
    }
    $saved=['mapping'=>[78=>1],'properties'=>[78=>'Sun'],'token'=>'mock-token','base_url'=>'https://good.example/']+hx_config();
    hx_store($saved);rejects(fn()=>hostex_admin('hostex_direct'));
    foreach([false,true] as $enabled){
        hx_store(array_replace($saved,['direct'=>true,'enabled'=>$enabled]));
        $file=hx_dir(false).'/config.enc';$raw=file_get_contents($file);
        check(!hx_config()['enabled'] && hx_config()['direct']);
        foreach(['hostex_enable','hostex_sync_now','hostex_save','hostex_map'] as $action)rejects(fn()=>hostex_admin($action));
        foreach(['zh','ja','en'] as $lang){
            ob_start();hostex_panel();$html=ob_get_clean();
            check(str_contains($html,'hostex_disable'));
            foreach(['reservation_code','mock-token','hostex_enable','hostex_sync_now','hostex_direct'] as $text)check(!str_contains($html,$text));
        }
        check(file_get_contents($file)===$raw);
        hostex_admin('hostex_disable');check(hx_config()===$saved && !$calls);
    }
    ob_start();hostex_panel();$html=ob_get_clean();
    check(!str_contains($html,'hostex_direct') && str_contains($html,'hostex_enable'));
    $_POST=['mapping'=>[78=>'1']];hostex_admin('hostex_map');hostex_admin('hostex_enable');
    check(hx_config()['enabled'] && $calls===['POST']);
    ''')


def test_prefill():
    run_php(r'''
    function panel(){ob_start();hostex_panel();return ob_get_clean();}
    $_SERVER = ['HTTPS'=>'on','SERVER_NAME'=>'good.example','HTTP_HOST'=>'good.example:443','SCRIPT_NAME'=>'/sub/admin.php','HTTP_X_FORWARDED_HOST'=>'fake.example'];
    check(str_contains(panel(),'value="https://good.example/sub/" required') && !hx_config()['base_url']);
    $_SERVER['SCRIPT_NAME']='/admin.php';check(str_contains(panel(),'value="https://good.example/"'));
    $_SERVER['HTTPS']='off';check(str_contains(panel(),'value="" required'));
    $_SERVER['HTTPS']='on';$_SERVER['HTTP_HOST']='fake.example';check(str_contains(panel(),'value="" required'));
    $_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='bad.example';check(str_contains(panel(),'value="" required'));
    $c=hx_config();$c['base_url']='https://saved.example/';hx_store($c);
    check(str_contains(panel(),'value="https://saved.example/"'));
    ''')


def test_api_status():
    run_php(r'''
    function curl_exec($ch){return json_encode(['error_code'=>$GLOBALS['code'],'message'=>'private']);}
    foreach([[200,400,'hostex_http_400'],[403,400,'hostex_http_403'],[200,'private','hostex_response'],[200,429,'hostex_http_429']] as [$status,$code,$expected]){
        try{hx_request('mock','GET','properties');throw new Exception('expected failure');}
        catch(RuntimeException $e){check($e->getMessage()===$expected);}
    }
    ''')


def test_manual_sync():
    run_php(r'''
    function panel(){ob_start();hostex_panel();return ob_get_clean();}
    function hx_manual_sync(){global $runs,$error;$runs++;if($error)throw new RuntimeException($error);}
    function hx_health(){return ['last_worker'=>$GLOBALS['worker']??0,'pending'=>3,'failed'=>2,'scan_failures'=>1,'last_near'=>4,'next_retry'=>5,'next_near'=>6,'next_full'=>7,'last_scan'=>1,'last_webhook'=>2,'last_success'=>3,'succeeded'=>17,'scanning'=>true,'last_error'=>$GLOBALS['reason']];}
    $runs=0;$error='';$reason='hostex_http_401';
    check(!str_contains(panel(),'hostex_sync_now'));rejects(fn()=>hostex_admin('hostex_sync_now'));check(!$runs);
    $c=hx_config();$c['enabled']=true;hx_store($c);
    foreach(['zh'=>'立即同步','ja'=>'今すぐ同期','en'=>'Sync now'] as $lang=>$label){
        $html=panel();check(str_contains($html,'hostex_worker.php') && str_contains($html,'{{cf.registration_link}}'));check(str_contains($html,$label)&&str_contains($html,'401')&&str_contains($html,'17'));
        check(preg_match('~<form [^>]*><input name="csrf">\s*<button [^>]*value="hostex_sync_now"~',$html));
    }
    check(str_contains($html,'readonly value="{{cf.registration_link}}"') && str_contains($html,'every 5 minutes'));
    check(str_contains($html,'Check cron'));
    foreach(['Last near-term scan','Last full scan','Next retry','Next full scan','Next near-term scan'] as $text)check(str_contains($html,$text));
    check(str_contains($html,getcwd().'/hostex_worker.php') && str_contains($html,'スケジュールの追加'));
    check(substr_count($html,'role="switch"')===2);
    check(str_contains($html,'<code>*/5</code>')&&!str_contains($html,'0,5,10,'));
    check(str_contains($html,'class="hx-command">'.e(hx_cron_arg(hx_cli_path() ?: '/PATH/TO/php').' '.hx_cron_arg(getcwd().'/hostex_worker.php')).'</textarea>'));
    check(hx_cron_arg('/home/a-b.c_1/php')==='/home/a-b.c_1/php');
    foreach(["/a b/php","/a'b/php",'/x;id','/x%y'] as $path)check(hx_cron_arg($path)===escapeshellarg($path));
    $worker=time()-301;check(!str_contains(panel(),'Check cron'));
    $worker=time()-901;check(str_contains(panel(),'Check cron'));
    $worker=time();$html=panel();check(!str_contains($html,'Check cron') && str_contains($html,date('Y-m-d H:i:s T',$worker)));
    $lock=fopen(hx_dir(true).'/admin.lock','c');flock($lock,LOCK_EX);
    hostex_admin('hostex_sync_now');check($runs===1);fclose($lock);
    $reason='private details';$error='hostex_http_400';rejects(fn()=>hostex_admin('hostex_sync_now'));
    $html=panel();check(str_contains($html,'400')&&!str_contains($html,'private details'));
    check(!str_contains(panel(),'(400)'));
    $reason='hostex_http_503';check(str_contains(panel(),'Hostex service'));
    $reason='hostex_request';check(!str_contains(panel(),'401'));
    foreach(['missing'=>'reservation not found','verify'=>'write verification','job'=>'guest count','scan'=>'scan failed','api'=>'API request'] as $key=>$text){
        $reason='hostex_'.$key;check(str_contains(panel(),$text));
    }
    ''')


def test_relay_interlock():
    run_php(r"""
    function relay_accepts(){return true;}
    $c=['enabled'=>true,'mapping'=>[78=>1],'properties'=>[78=>'Sun']]+hx_config();hx_store($c);
    rejects(fn()=>hostex_admin('hostex_disable'));check(hx_config()===$c);
    $c['enabled']=false;hx_store($c);$_POST=['mapping'=>[]];
    rejects(fn()=>hostex_admin('hostex_map'));check(hx_config()===$c);
    """)


def test_progress():
    run_php(r'''
    function curl_exec($ch){throw new Exception('unexpected request');}
    function flags($p,$t){$c=hx_config();check(($c['progress']??null)===$p && ($c['tags']??null)===$t);}
    flags(false,false);
    $c=hx_config();unset($c['progress'],$c['tags']);hx_store($c);flags(false,false);
    $_POST=['progress'=>'1','tags'=>'1'];rejects(fn()=>hostex_admin('hostex_progress'));
    $c['enabled']=true;hx_store($c);flags(false,false);
    hostex_admin('hostex_progress');flags(true,true);
    $_POST=['tags'=>'1'];hostex_admin('hostex_progress');flags(false,false);
    $_POST=['progress'=>'1'];hostex_admin('hostex_progress');flags(true,false);
    $_POST['tags']='1';hostex_admin('hostex_progress');hostex_admin('hostex_disable');flags(false,false);
    hx_store(['progress'=>'false','tags'=>true]+$c);flags(false,false);
    hx_store(['direct'=>true,'progress'=>true,'tags'=>true]+$c);rejects(fn()=>hostex_admin('hostex_progress'));
    hostex_admin('hostex_disable');flags(false,false);
    ''')


def test_tag_api():
    run_php(r'''
    function curl_exec($ch){return '{"error_code":200}';}
    $path='reservations/A%3AB.1/tags';$body=['tag_name'=>'未登记'];
    $c=['enabled'=>true,'token'=>'mock','progress'=>true]+hx_config();hx_store($c);
    rejects(fn()=>hx_api('POST',$path,$body));
    $c['tags']=true;hx_store($c);
    foreach(['POST','DELETE'] as $method){
        foreach(['未登记','部分登记','人数待核对','登记完成'] as $tag){
            hx_api($method,$path,['tag_name'=>$tag]);
            check($options[CURLOPT_CUSTOMREQUEST]===$method && json_decode($options[CURLOPT_POSTFIELDS],true)===['tag_name'=>$tag]);
        }
        foreach([[],['tag_name'=>'other'],['tag_name'=>true],$body+['extra'=>1]] as $bad)rejects(fn()=>hx_api($method,$path,$bad));
        foreach(['../','%2F','%2e','.',str_repeat('a',129)] as $bad)rejects(fn()=>hx_api($method,'reservations/'.$bad.'/tags',$body));
    }
    foreach(['GET','PATCH','PUT'] as $method)rejects(fn()=>hx_api($method,$path,$body));
    hx_api('DELETE','webhooks/1');check(!isset($options[CURLOPT_POSTFIELDS]));
    ''')


def test_progress_panel():
    run_php(r'''
    function panel(){ob_start();hostex_panel();return ob_get_clean();}
    check(!str_contains(panel(),'hostex_progress'));
    hx_store(['enabled'=>true]+hx_config());
    foreach(['zh'=>'登记进度','ja'=>'登録状況','en'=>'Registration progress'] as $lang=>$title){
        $html=panel();check(str_contains($html,$title));
        foreach(['link','status','progress','remaining'] as $key)check(substr_count($html,'readonly value="{{cf.registration_'.$key.'}}"')===1);
        foreach(['pending','partial','complete','n/N','未登记','部分登记','人数待核对','登记完成'] as $word)check(str_contains($html,$word));
        check(preg_match('~<form [^>]*><input name="csrf">((?:(?!</form>).)*)value="hostex_progress"~s',$html,$m));
        foreach(['progress','tags'] as $key)check(str_contains($m[1],'name="'.$key.'"')&&!str_contains($m[1],'checked'));
    }
    $_POST=['progress'=>'1','tags'=>'1'];hostex_admin('hostex_progress');check(substr_count(panel(),'1" checked')===2);
    ''')


if __name__ == '__main__':
    test_relay_interlock()
    test_progress_panel()
    test_tag_api()
    test_progress()
    test_retired_direct()
    test_manual_sync()
    test_api_status()
    test_prefill()
    test_private_config()
    test_admin()