import tempfile, shutil, subprocess, json, pathlib, os, concurrent.futures, hashlib, hmac, threading, http.server, urllib.parse, time
import html, re
root=pathlib.Path(__file__).resolve().parents[1]
tmp=tempfile.TemporaryDirectory()
import atexit
atexit.register(os.chdir,os.getcwd())
os.chdir(tmp.name)
for f in root.glob('*.php'): shutil.copy(f,'.')
shutil.copytree(root/'api','api')
shutil.copytree(root/'assets','assets')
def php(s):
    r=subprocess.run(['php','-r',s],capture_output=True,encoding='utf8',check=True)
    assert not r.stderr,r.stderr[:150]
    return r.stdout
def db(s): return php("require 'app.php';require 'integration.php';"+s)
db("""$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('嵐ホテル鶯谷','one','one',''),('嵐ホテル大塚','two','two','')");
query("INSERT INTO settings VALUES('integration_api','1')");
foreach(['1','2','12'] as $n)query("INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,read_names) VALUES(:h,:ids,'',1)",['h'=>hash('sha256',str_repeat($n,42)),'ids'=>json_encode(array_map('intval',str_split($n)))]);""")
def api(q,key='2',err=None):
    r=json.loads(php("$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_AUTHORIZATION']='Bearer "+key*42+"';parse_str('"+q+"',$_GET);require 'api/v1/registrations.php';"))
    assert r.get('error',{}).get('code')==err,r.keys()
    assert 'PRIVATE' not in str(r)
    return r
def submit(names):
    guests=[dict(name=n,age=str([30,0,6][i]),sex='other',nationality='Japan',passport_mode='domestic',address='PRIVATE',contact='PRIVATE',previous_place='PRIVATE',next_place='PRIVATE') for i,n in enumerate(names)]
    data=dict(hotel='two',guests=guests,guest_count=str(len(names)),arrival='2027-01-10T15:00',departure='2027-01-13T10:00',upload_count='0')
    return json.loads(php("""$_SERVER['REQUEST_METHOD']='POST';$_POST=json_decode('"""+json.dumps(data,ensure_ascii=False)+"""',true);
    """+"""$_POST+=json_decode('"""+db("echo json_encode(['reference'=>$k=strtoupper(bin2hex(random_bytes(16))),'form_issued_at'=>(string)($t=time()),'form_signature'=>registration_form_signature($k,2,$t)]);")+"""',true);require 'submit.php';"""))['reference']
for lang in ['zh','ja']:
    assert '<form' in php("$_GET=['hotel'=>'two','lang'=>'"+lang+"'];$_SERVER['REQUEST_METHOD']='GET';require 'index.php';")
    assert '<form' in php("$_GET=['lang'=>'"+lang+"'];$_SERVER['REQUEST_METHOD']='GET';require 'admin.php';")
a=submit(['Example Mei Lin','Example Kai Lin'])
b=submit(['Example Hana Cho'])
q='hotel_id=2&check_in=2027-01-10&check_out=2027-01-13'
assert api(q)['total']==2 and sum(x['guest_count'] for x in api(q)['data'])==3
assert api('registration_id='+a)['data'][0]['guest_names']==['Example Mei Lin','Example Kai Lin']
api(q,'3','unauthorized')
api(q,'1','hotel_forbidden')
api('registration_id='+a,'1','registration_not_found')
api('hotel_id=2&check_in=2027-02-30',err='invalid_date')
assert api('hotel_id=2&check_in=2027-01-13')['total']==0
since='hotel_id=2&updated_since=2020-01-01T00:00:00Z'
snap=api(since+'&limit=1')
def change(sql,event='updated',commit='COMMIT'):
    db('$db->exec("BEGIN IMMEDIATE;UPDATE bookings SET '+sql+' WHERE id=1");integration_emit("registration.'+event+'",1);$db->exec("'+commit+'");')
change("arrival='2027-01-11T01:00'")
assert api(since+'&limit=1&page=2&snapshot='+str(snap['snapshot']))['total']==2
assert api(since)['data'][-1]['previous']['check_in']=='2027-01-10'
change('hotel_id=1')
assert api(since)['data'][-1]['status']=='moved' and 'guest_names' not in api(since)['data'][-1]
change('hotel_id=2')
change("deleted_at='2027-01-11T01:00:00+09:00'",'deleted')
assert 'guest_names' not in api('registration_id='+a)['data'][0]
change('deleted_at=NULL','restored')
change('guest_count=5')
assert 'guest_count_mismatch' in api('registration_id='+a)['data'][0]['data_issues']
change('hotel_id=1','updated','ROLLBACK')
assert api('registration_id='+a)['total']==1
c=submit(['王明','王明','Éva'])
assert api('registration_id='+c)['data'][0]['guest_names']==['王明','王明','Éva']
assert api('hotel_id=2&check_in=2027-01-11')['total']==1
assert api('hotel_id=2&check_out=2027-01-13')['total']==3
print('PHP submission, lookup, scopes, stay, revisions, rollback OK')
api(since+'&limit=x',err='invalid_number')