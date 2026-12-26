import tempfile, shutil, subprocess, json, pathlib, os, sqlite3
root=pathlib.Path(__file__).resolve().parents[1]
tmp=tempfile.TemporaryDirectory()
import atexit
atexit.register(os.chdir,os.getcwd())
os.chdir(tmp.name)
for f in root.glob('*.php'): shutil.copy(f,'.')
shutil.copytree(root/'api','api')
shutil.copytree(root/'assets','assets')
def php(s):
    r=subprocess.run(['php','-d','session.save_path='+tmp.name,'-r',s],capture_output=True,encoding='utf8',check=True)
    assert not r.stderr,r.stderr[:150]
    return r.stdout
def db(s): return php("require 'app.php';"+s)
db("""$db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('嵐ホテル鶯谷','one','one',''),('嵐ホテル大塚','two','two','')");""")
def submit(names):
    guests=[dict(name=n,age=str([30,0,6][i]),sex='other',nationality='Japan',passport_mode='domestic',address='PRIVATE',contact='PRIVATE',previous_place='PRIVATE',next_place='PRIVATE') for i,n in enumerate(names)]
    data=dict(hotel='two',guests=guests,guest_count=str(len(names)),arrival='2027-01-10T15:00',departure='2027-01-13T10:00',upload_count='0')
    return json.loads(php("""$_SERVER['REQUEST_METHOD']='POST';$_POST=json_decode('"""+json.dumps(data,ensure_ascii=False)+"""',true);
    """+"""$_POST+=json_decode('"""+db("echo json_encode(['reference'=>$k=strtoupper(bin2hex(random_bytes(16))),'form_issued_at'=>(string)($t=time()),'form_signature'=>registration_form_signature($k,2,$t)]);")+"""',true);require 'submit.php';"""))['reference']
for lang in ['zh','ja']:
    assert '<form' in php("$_GET=['hotel'=>'two','lang'=>'"+lang+"'];$_SERVER['REQUEST_METHOD']='GET';require 'index.php';")
    assert '<form' in php("$_GET=['lang'=>'"+lang+"'];$_SERVER['REQUEST_METHOD']='GET';require 'admin.php';")
with sqlite3.connect('private/hotel.sqlite') as conn:
    for names in [['Example Mei Lin','Example Kai Lin'],['Example Hana Cho'],['王明','王明','Éva']]:
        ref=submit(names)
        booking,=conn.execute('SELECT id,hotel_id,arrival,departure,guest_count FROM bookings WHERE reference=?',(ref,))
        assert booking[1:]==(2,'2027-01-10T15:00','2027-01-13T10:00',len(names))
        assert conn.execute('SELECT name,address FROM guests WHERE booking_id=? ORDER BY id',(booking[0],)).fetchall()==[(name,'PRIVATE') for name in names]
        assert php("$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTPS']='on';$_GET=['registration_id'=>'"+ref+"'];register_shutdown_function(function(){echo http_response_code();});require 'api/v1/registrations.php';")=='410'
    assert conn.execute('SELECT count(*) FROM bookings').fetchone()==(3,)
conn.close()
print('Guest registration, multilingual names, stay dates and private lookup retirement OK')
