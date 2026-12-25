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
    r=subprocess.run(['php','-d','curl.cainfo='+str(pathlib.Path('cert.pem').resolve()),'-r',s],capture_output=True,encoding='utf8',check=True)
    assert not r.stderr,r.stderr[:150]
    return r.stdout
def db(s): return php("require 'app.php';require 'integration.php';"+s)
db("""$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('嵐ホテル鶯谷','one','one',''),('嵐ホテル大塚','two','two','')");
query("INSERT INTO settings VALUES('integration_api','1'),('integration_webhook','1')");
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

import ssl,datetime
from cryptography import x509
from cryptography.hazmat.primitives import hashes,serialization
from cryptography.hazmat.primitives.asymmetric import rsa
key=rsa.generate_private_key(public_exponent=65537,key_size=2048)
name=x509.Name([x509.NameAttribute(x509.NameOID.COMMON_NAME,'receiver.test')])
now=datetime.datetime.now(datetime.timezone.utc)
cert=(x509.CertificateBuilder().subject_name(name).issuer_name(name).public_key(key.public_key()).serial_number(1)
      .not_valid_before(now-datetime.timedelta(hours=1)).not_valid_after(now+datetime.timedelta(days=1))
      .add_extension(x509.SubjectAlternativeName([x509.DNSName('receiver.test')]),False)
      .add_extension(x509.BasicConstraints(ca=True,path_length=None),True).sign(key,hashes.SHA256()))
pathlib.Path('cert.pem').write_bytes(cert.public_bytes(serialization.Encoding.PEM))
pathlib.Path('key.pem').write_bytes(key.private_bytes(serialization.Encoding.PEM,serialization.PrivateFormat.PKCS8,serialization.NoEncryption()))
secret=b'1'*64
secret_tmp=tempfile.TemporaryDirectory()
os.environ['ARASHI_SECRET_DIR']=secret_tmp.name
(pathlib.Path(secret_tmp.name)/'arashi.key').write_bytes(secret)
seen={}
def verify(t,b,s):
    return abs(time.time()-int(t))<300 and hmac.compare_digest(s,'sha256='+hmac.new(secret,t.encode()+b'.'+b,hashlib.sha256).hexdigest())
class Receiver(http.server.BaseHTTPRequestHandler):
    def log_message(self,*args):pass
    def do_POST(self):
        b=self.rfile.read(int(self.headers['Content-Length']))
        t=self.headers['X-Arashi-Timestamp']
        s=self.headers['X-Arashi-Signature']
        assert verify(t,b,s) and not verify(t,b+b' ',s)
        event=json.loads(b)
        assert event['event_id']==self.headers['X-Arashi-Event-ID'] and event['event']==self.headers['X-Arashi-Event']
        self.server.received=getattr(self.server,'received',0)+1
        assert set(event['data'])<=set('registration_id revision hotel_id check_in check_out guest_count previous'.split())
        assert b'Example' not in b and b'PRIVATE' not in b
        assert seen.setdefault(event['event_id'],b)==b
        self.send_response(getattr(self.server,'reply',204));self.end_headers()
        self.wfile.write(b'PRIVATE response')
server=http.server.HTTPServer(('127.0.0.1',0),Receiver)
ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.load_cert_chain('cert.pem','key.pem')
server.socket=ctx.wrap_socket(server.socket,server_side=True)
port=server.server_port
w=pathlib.Path('delivery.php' if pathlib.Path('delivery.php').exists() else 'integration_worker.php')
w.write_text(w.read_text(encoding='utf8').replace('integration_target($url)',f"['receiver.test','127.0.0.1',{port}]"),encoding='utf8')
db(f"""query("INSERT INTO settings VALUES('integration_webhook_url','https://receiver.test:{port}/events')");""")
def work(_):php("require 'integration_worker.php';")
threading.Thread(target=server.serve_forever,daemon=True).start()
with concurrent.futures.ThreadPoolExecutor(2) as pool:list(pool.map(work,range(2)))
assert len(seen)==9,len(seen)
assert api(q)['total']==2
assert api('registration_id='+b)['data'][0]['guest_count']==1
assert api('registration_id='+json.loads(next(iter(seen.values())))['data']['registration_id'])['total']==1
db("""$db->exec("UPDATE integration_outbox SET delivered_at=NULL,available_at='' WHERE id=1");""")
work(0);assert len(seen)==9
assert db("echo $db->querySingle('SELECT attempts FROM integration_outbox WHERE id=1');")=='2'
server.shutdown();server.server_close()
db("integration_queue('webhook.test',0,[]);")
offline=subprocess.run(['php','integration_worker.php'],capture_output=True,text=True)
assert offline.returncode==1 and offline.stderr.strip() in ('connect_failed','timeout'),offline.stderr
assert db("echo $db->querySingle('SELECT attempts FROM integration_outbox ORDER BY id DESC LIMIT 1');")=='1'
server=http.server.HTTPServer(('127.0.0.1',port),Receiver);server.socket=ctx.wrap_socket(server.socket,server_side=True)
threading.Thread(target=server.serve_forever,daemon=True).start()
db("""$db->exec("UPDATE integration_outbox SET available_at='' WHERE delivered_at IS NULL");""")
work(0);assert len(seen)==10
php("""session_id('deliverytest');require 'app.php';$db->exec("INSERT INTO admins VALUES(1,'demo','sample')");
    $_SESSION=['admin_id'=>1,'auth_stamp'=>'sample','csrf'=>'demo'];""")
# Help must be usable without disclosing it on the public/login page or sending a test.
def help_page(lang, authenticated, view='integration'):
    session = "session_id('deliverytest');" if authenticated else ''
    return php(session+"$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';$_GET=['view'=>'"+view+"','lang'=>'"+lang+"'];require 'admin.php';")
for language,title in [('zh','Webhook 设置指南'),('ja','Webhook 設定ガイド'),('en','Webhook setup guide')]:
    assert 'id="webhook-guide"' not in help_page(language,False)
    guide_page=help_page(language,True)
    assert 'id="webhook-guide"' in guide_page and title in guide_page, language
    guide=guide_page.split('id="webhook-guide"',1)[1].split('</section>',1)[0]
    assert guide.count('<details')>=6 and '<form' not in guide and '<script' not in guide
    for word in ('webhook.test','X-Arashi-Signature','Hostex','Hermes','registration.created','registration.restored','Cron','nginx','secret_unavailable','/api/v1/registrations'):
        assert word in guide, word
    assert secret.decode() not in guide_page and 'receiver.test' not in guide
    retry_title={'zh':'自动补发（可选）','ja':'自動再送（任意）','en':'Automatic retries (optional)'}[language]
    retry=re.search(r'<details>\s*<summary>'+re.escape(retry_title)+r'</summary>(.*?)</details>',guide_page,re.S)
    assert retry, language
    commands=[html.unescape(cmd) for cmd in re.findall(r'<code>(.*?)</code>',retry.group(1),re.S)]
    live=f"/usr/local/bin/php '{pathlib.Path('integration_worker.php').resolve()}'"
    assert commands==[live+' --check',live], (language,commands)
    assert 'id="webhook-guide"' not in help_page(language,True,'update')
help_page('zh',True)  # Restore the admin session language for the edit tests below.
assert php("require 'webhook_guide.php';")==''
assert len(seen)==10
print('Admin-only guide, languages, redaction and passive reads OK')
def admin(action,row=0):
    page=php("""session_id('deliverytest');$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';
    $_GET=['view'=>'integration'];$_POST=['action'=>'"""+action+"""','event_row_id'=>'"""+str(row)+"""','csrf'=>'demo'];require 'admin.php';""")
    assert 'PRIVATE response' not in page and secret.decode() not in page
    return page
db("integration_queue('webhook.test',0,[]);")
before=subprocess.run(['php','integration_worker.php','--check'],capture_output=True,text=True,check=True)
assert 'config_ok' in before.stdout and 'pending=1' in before.stdout and len(seen)==10
page=admin('integration_test')
assert 'HTTP 204' in page and len(seen)==11
assert 'integration_worker.php' in page
assert '无需 Cron' in page and 'CLI + Cron' not in page
assert 'sent=1' in page,db("echo $db->querySingle('SELECT value FROM integration_settings LIMIT 1');")
assert db("echo $db->querySingle('SELECT attempts FROM integration_outbox WHERE id=11');")=='0'
server.reply=503
assert 'HTTP 503' in admin('integration_test')
assert len(seen)==12
server.reply=204
assert 'HTTP 204' in admin('integration_retry',13) and len(seen)==12
assert db("echo $db->querySingle('SELECT attempts FROM integration_outbox WHERE id=13');")=='2'
assert 'HTTP 204' not in admin('integration_retry',13)
# Model the FPM response boundary in the temporary CLI copy.
submission=pathlib.Path('submit.php')
submission.write_text(submission.read_text(encoding='utf8').replace('<?php',"""<?php
function fastcgi_finish_request(){file_put_contents('finished','yes');return true;}
""",1),encoding='utf8')
new_id=submit(['Example New'])
assert pathlib.Path('finished').exists() and len(seen)==13
assert json.loads(list(seen.values())[-1])['data']['registration_id']==new_id
assert db("echo $db->querySingle('SELECT attempts FROM integration_outbox WHERE id=11');")=='0'
work(0);assert len(seen)==14
print('Admin test 204/503, targeted retry, post-commit delivery and cron recovery OK')
# Plain PHP without a response-finishing API or a scheduled worker.
shutil.copy(root/'submit.php',submission)
def last_event():
    return json.loads(list(seen.values())[-1])
plain=submit(['Example Plain'])
assert last_event()['data'].get('registration_id')==plain, 'new registration needs a worker on plain PHP'
assert last_event()['event']=='registration.created'
# Exercise real admin POST handlers, not the worker or direct SQL changes.
def modify(action):
    return php("""session_id('deliverytest');$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';
        $_GET=['view'=>'records','hotel_id'=>'2'];
        $_POST=['action'=>'"""+action+"""','csrf'=>'demo','id'=>'2','hotel_id'=>'2','guest_count'=>'2',
            'arrival'=>'2027-01-11T15:00','departure'=>'2027-01-13T10:00',
            'guests'=>[3=>['name'=>'Example Hana Cho']]];require 'admin.php';""")
for rev,(action,kind) in enumerate([('edit','updated'),('add_roster_guest','updated'),
                                   ('delete','deleted'),('restore','restored')],2):
    count=len(seen)
    received=server.received
    modify(action)
    assert server.received==received+1
    assert len(seen)==count+1, action+' did not deliver exactly one event'
    event=last_event()
    assert event['event']=='registration.'+kind and event['data']['registration_id']==b
    assert event['data']['revision']==rev
    if action=='edit':
        assert event['data']['previous']['check_in']=='2027-01-10'
        def edit_effects():
            revision=db("echo $db->querySingle('SELECT max(revision) FROM integration_changes WHERE booking_id=2');")
            queued=db("echo $db->querySingle('SELECT count(*) FROM integration_outbox');")
            return revision,queued,server.received
        before_edit=edit_effects()
        assert '记录已保存。' in modify('edit')
        after_edit=edit_effects()
        assert after_edit==before_edit, ('identical edit changed revision, outbox or HTTP count',before_edit,after_edit)
modify('restore')
assert server.received==received+1 and len(seen)==count+1, 'no-op restore must not notify'
print('No Cron: created, edited, added companion, deleted, restored and no-op OK')
# A local configuration problem must be visible on the affected pending row.
def latest_row():
    return json.loads(db("echo json_encode(rows('SELECT * FROM integration_outbox ORDER BY id DESC LIMIT 1')[0]);"))
keyfile=pathlib.Path(secret_tmp.name)/'arashi.key'
keyfile.unlink()
missing=submit(['Example Configuration'])
row=latest_row()
assert row['last_error']=='secret_unavailable' and not row['delivered_at'], 'missing secret not recorded'
keyfile.write_bytes(secret)
assert 'HTTP 204' in admin('integration_retry',row['id'])
assert last_event()['data']['registration_id']==missing
server.reply=503
failed=submit(['Example Offline'])
row=latest_row()
assert not row['delivered_at'] and row['last_error']=='http_503' and row['attempts']==1
assert api('registration_id='+failed)['total']==1
server.reply=204
assert 'HTTP 204' in admin('integration_retry',row['id'])
assert latest_row()['attempts']==2 and latest_row()['delivered_at']
assert last_event()['event_id']==row['event_id'] and last_event()['data']['registration_id']==failed
print('Missing key and HTTP 503 preserve registration and targeted manual retry OK')
# Force a real transaction failure after enqueue, then check both sides of the boundary.
received=server.received
last=latest_row()
db("""$db->exec("CREATE TRIGGER abort_delivery AFTER INSERT ON integration_outbox BEGIN SELECT RAISE(ABORT,'test rollback'); END");""")
rejected=subprocess.run(['php','-r',"""session_id('deliverytest');$_SERVER['REQUEST_METHOD']='POST';
    $_POST=['action'=>'delete','csrf'=>'demo','id'=>'2','hotel_id'=>'2'];require 'admin.php';"""],capture_output=True,text=True,check=True)
assert 'Hotel admin:' in rejected.stderr and latest_row()==last
assert db("echo $db->querySingle('SELECT deleted_at IS NULL FROM bookings WHERE id=2');")=='1'
db("""$db->exec("DROP TRIGGER abort_delivery; UPDATE settings SET value='0' WHERE key='integration_webhook'");""")
assert submit(['Example Disabled']) and latest_row()==last and server.received==received
print('Rollback and disabled webhook: no new queue entry or outbound request OK')
server.shutdown();server.server_close()
db("""$db->exec("UPDATE integration_rate SET hits=120,expires_at=2147483647");""")
api(q,err='rate_limited')
print('Local TLS, HMAC, tamper, duplicate, concurrent workers, offline retry and throttle OK')
