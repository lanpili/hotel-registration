"""Run the previous unmodified updater with the candidate archive. No live data."""
import hashlib
import io
import json
from pathlib import Path
import sqlite3
import subprocess
import sys
import tempfile
import zipfile

BASES = [('3.1.0','57e6c06e519f4530d94fc3c7a61571ffd040d4ae','2'),
         ('3.1.8','5182f29560678fa745de84c8f046f90f933d8a80','2'),
         ('3.5.0','34cc4d43058b7d822089367d6a2845b2fd24d93f','3'),
         ('3.5.1','eca41dc9e5969695e61ece8879cffc958c7c02a1','3'),
         ('3.6.0','8ed8a1eaca2b43f458f1f010313afb4ca2b612f6','4'),
         ('3.7.0','dd1d59188ba5226b5fd8a374e47f43cb59d2202b','4'),
         ('3.7.1','0e37eabb16e6badcbd6f9eaabdd74909ea758ad6','4'),
         ('3.7.2','c07f9a2c0f7b105e9646ee4321df57fd6de45b1f','4'),
         ('3.7.3','d1f1fe62bf153d7ffa929a470f9d94c03c06f1fd','4'),
         ('3.7.4','a8964bb0ef2dd3ff9afd72458f6ccdd23aedb219','5'),
         ('4.0.0','9c69d5520fc14cb7708149f798b65e654e086c08','5'),
         ('4.0.1','1c82d74c436363e8a9f495adfe9435308ea799cd','5'),
         ('4.0.2','e78d3169bcf0afd298367d9eef9cc0ea174cd324','5'),
         ('4.0.3','f229416b5f97f7392975a9e485aaef643e1850ed','5'),
         ('4.1.0','3925ea8ba194aa48233b98bf77ba805f6ee2435e','5'),
         ('4.1.1','6fc508efe6cdf6b8c0c7073ad9a662c5a245d26c','5'),
         ('4.1.2','1530faf94ee7df1fbe3939e56ec43a185a569a5a','5'),
         ('4.2.0','fea773e0aa07537e5cd3bb2bedd1a051656277c4','6'),
         ('4.2.1','c4434c87a089b073ce9aeeeb9ed665fb1929c301','6'),
         ('4.2.2','a6daf4338fb8e6acf392157ccbee8d2eef021f67','6'),
         ('4.2.3','f7eaffaee6c2af7417cb463c38b0bbf8df09f5ff','6'),
         ('4.2.4','49ba2fd5d79861e3068ad16acacd93ac0724f68a','6'),
         ('4.2.5','84e5a6ab91b04f03e6b43e355a62dc618c5a1f0d','6'),
         ('4.2.6','9baf82ded3ec3c9aa06d9233e9ca5c078f87517d','6')]
ROOT = Path(__file__).resolve().parents[1]
OUT = Path(sys.argv[1]).resolve()
feed = json.loads((OUT / 'latest.json').read_text())
version = feed['version']
package = OUT / f'hotel-update-v3-{version}.zip'
assert package.stat().st_size == feed['size']
assert hashlib.sha256(package.read_bytes()).hexdigest() == feed['sha256']
with zipfile.ZipFile(package) as archive:
    assert archive.testzip() is None
    manifest = json.loads(archive.read('manifest.json'))
    assert manifest['version'] == version
    allowed = set(manifest['files'])
    assert {'api/v1/registrations.php','invitations.php','invitation_api.php','desk.php','orders.php','orders_panel.php','orders_import.php','monthly.php','languages.php','assets/desk.css'} <= allowed
    modules = {'key_controls.php','key_display.php','key_reveal.php','bot_key.php','relay_api.php','attendance_api.php','relay.php','attendance.php','relay_panel.php','hostex.php','hostex_panel.php','hostex_webhook.php','hostex_worker.php',
               'hostex_sync.php','hostex_direct.php','sandbox.php','sandbox_panel.php'}
    assert not modules - allowed, modules - allowed
    assert set(archive.namelist()) == {'manifest.json'} | {'payload/'+n for n in allowed}
    for name in allowed:
        assert not name.startswith(('private/', 'tests/'))
        payload = archive.read('payload/'+name)
        assert payload == (ROOT / 'hotel-v3' / name).read_bytes(), name
        assert manifest['files'][name] == {'size':len(payload),'sha256':hashlib.sha256(payload).hexdigest()}
with tempfile.TemporaryDirectory() as clean:
    with zipfile.ZipFile(OUT.parent / f'hotel-v3-{version}.zip') as deployment:
        assert deployment.testzip() is None
        expected = allowed | {'runtime_guard.php','recovery.php','private/.htaccess','private/web.config'}
        assert set(deployment.namelist()) == {'hotel-v3/'+n for n in expected}
        for name in expected:
            assert deployment.read('hotel-v3/'+name) == (ROOT/'hotel-v3'/name).read_bytes(), name
        deployment.extractall(clean)
    fresh = Path(clean) / 'hotel-v3'
    start = subprocess.run(['php','-d','session.save_path='+clean,'-r',
        "$_SERVER['REQUEST_METHOD']='GET';$_SERVER['SCRIPT_NAME']='admin.php';require 'admin.php';"],cwd=fresh,capture_output=True,text=True)
    assert not start.returncode and not start.stderr and 'value="setup"' in start.stdout, start.stderr[:500]
    with sqlite3.connect(fresh/'private/hotel.sqlite') as db:
        for table in ('hotels','bookings','guests','admins','files','admin_audit','invitations'):
            assert db.execute('SELECT count(*) FROM '+table).fetchone()==(0,)
        assert db.execute('PRAGMA integrity_check').fetchone()==('ok',)
    db.close()
    print(f'Fresh installation {version}: {len(expected)} files, setup screen and empty database OK')
def upgrade(tmp, old, base, schema):
    previous = subprocess.check_output(['git','archive','--format=zip',base,'hotel-v3'],cwd=ROOT)
    with zipfile.ZipFile(io.BytesIO(previous)) as code:
        code.extractall(tmp)
    site = Path(tmp) / 'hotel-v3'
    def php(body):
        p = subprocess.run(['php','-d','session.save_path='+tmp,'-r',
                            "session_id('upgrade');require 'app.php'; require 'updater.php';require 'update_feed.php';"+body],
                           cwd=site,text=True,capture_output=True)
        assert p.returncode==0 and not p.stderr, (p.returncode,p.stderr[:500])
        return p.stdout
    assert php("""echo APP_VERSION;
        $db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('Sample','sample','sample','');
          INSERT INTO settings VALUES('default_hotel_id','1'),('integration_api','1'),('auto_backup_schedule','monthly');
          INSERT INTO admins VALUES(1,'Operator','example');
          INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at) VALUES('Example',1,'2027-01-02T15:00','2027-01-03T10:00',1,'');
          INSERT INTO guests(booking_id,name,nationality,address,contact) VALUES(1,'Demo','Japan','Sample','Example');");
        require 'integration.php';integration_emit('registration.created',1);
        $_SESSION=['admin_id'=>1,'auth_stamp'=>'example','csrf'=>'demo'];
        """)==old
    db = site/'private/hotel.sqlite'
    with sqlite3.connect(db) as conn:
        assert conn.execute("select value from app_meta where key='schema_version'").fetchone()==(schema,)
        # Old releases stored these credentials for both reads and invitations.
        conn.execute("INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,read_names) VALUES(?,'[1]','',1)",
                     (hashlib.sha256(b'x'*42).hexdigest(),))
        if schema in ('4','5','6'):
            conn.execute("""INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
                            VALUES(1,'demo','Example','DemoInviteToken1','2099-01-02','2099-01-03',2,strftime('%s','now')+86400)""")
            conn.execute('UPDATE bookings SET invitation_id=1 WHERE id=1')
            conn.execute("UPDATE guests SET sex='other',age=20,passport_mode='domestic',previous_place='A',next_place='B' WHERE booking_id=1")
        if schema=='3':
            conn.execute("""INSERT INTO admin_audit(occurred_at,admin_id,operator,action,hotel_id,outcome)
                            VALUES('2025-01-01',1,'Operator','monthly_xlsx',1,'ok')""")
    conn.close()
    marker=site/'private/files/sample/marker'
    marker.parent.mkdir(parents=True, exist_ok=True)
    marker.write_bytes(b'Example attachment marker')
    snapshots=site/'private/migration-snapshots'
    prior_snapshots=set(snapshots.glob('*.sqlite'))
    before=hashlib.sha256(db.read_bytes()).digest()
    # Pass filenames through argv-independent PHP string literals.
    manifest_path=json.dumps(str(OUT/'latest.json'))
    archive_path=json.dumps(str(package))
    assert php(f"$feed=parse_update_feed(file_get_contents({manifest_path}));stage_update_zip({archive_path},$feed);echo install_pending_update();")==version
    assert hashlib.sha256(db.read_bytes()).digest()==before
    assert php("echo APP_VERSION;")==version
    for retired in ('sandbox.php','sandbox_panel.php'):
        result=subprocess.run(['php','-r',"register_shutdown_function(function(){echo http_response_code();});require '"+retired+"';echo 'continued';"],cwd=site,capture_output=True)
        assert result.returncode==0 and result.stdout==b'410' and not result.stderr
    gone=subprocess.run(['php','-r', """
        $_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTPS']='on';
        $_SERVER['HTTP_AUTHORIZATION']='Bearer '.str_repeat('x',42);
        $_GET=['registration_id'=>'Example'];
        register_shutdown_function(static function(){echo http_response_code();});
        require 'api/v1/registrations.php';echo 'continued';
    """],cwd=site,capture_output=True)
    assert (gone.returncode,gone.stdout,gone.stderr)==(0,b'410',b''), old
    assert marker.read_bytes()==b'Example attachment marker'
    with sqlite3.connect(db) as conn:
        assert conn.execute('PRAGMA integrity_check').fetchone()==('ok',)
        assert not conn.execute('PRAGMA foreign_key_check').fetchall()
        assert conn.execute("select value from app_meta where key='schema_version'").fetchone()==('6',)
        assert conn.execute('select reference,submission_hash,invitation_id from bookings').fetchone()==('Example',None,1 if schema in ('4','5','6') else None)
        assert conn.execute('select name,address,contact from guests').fetchall()==[('Demo','Sample','Example')]
        assert conn.execute('select count(*) from integration_changes').fetchone()==(1,)
        assert conn.execute("select value from settings where key='integration_api'").fetchone()==('1',)
        assert not conn.execute("SELECT 1 FROM sqlite_master WHERE name='integration_outbox'").fetchone(), 'obsolete notification queue remains'
    conn.close()
    if schema in ('4','5','6'):
        assert len(set(snapshots.glob(f'schema-{schema}-*.sqlite'))-prior_snapshots)==int(schema!='6')
        assert php("require_once 'invitations.php';echo invitation_resolve('DemoInviteToken1')['order_id'],':',invitation_progress(1);")=='Example:1'
    else:
        assert len(list(snapshots.glob(f'schema-{schema}-*.sqlite')))==1
    for name in allowed:
        assert (site/name).read_bytes()==(ROOT/'hotel-v3'/name).read_bytes(),name
    for entry in ['orders_import.php','orders.php','orders_panel.php']:
        stopped=subprocess.run(['php',entry],cwd=site,capture_output=True)
        assert stopped.returncode==2 and b'retired' in stopped.stderr
    stub=subprocess.run(['php','-r',
        "register_shutdown_function(static function(){echo http_response_code();});require 'monthly.php';echo 'continued';"],
        cwd=site,capture_output=True)
    assert stub.returncode==0 and not stub.stderr and stub.stdout==b'410'
    views=('home','orders','records','monthly','monthly&xlsx=1&scope=all','hotels','settings','backup','audit','integration','password')
    for view in views:
        html=subprocess.run(['php','-d','session.save_path='+tmp,'-r',
             "session_id('upgrade');$_SERVER['REQUEST_METHOD']='GET';$_SERVER['SCRIPT_NAME']='admin.php';parse_str('view="+view+"',$_GET);require 'admin.php';"],cwd=site,capture_output=True,text=True)
        assert html.returncode==0 and not html.stderr and 'admin-toolbar' in html.stdout and 'card login' not in html.stdout, (view,html.stderr[:400])
        assert 'view=orders&amp;' not in html.stdout and 'data-kpi=' not in html.stdout
        nav=html.stdout.split('toolbar admin-toolbar',1)[1].split('</nav>',1)[0]
        assert nav.count('<a ')==4 and 'view=monthly' not in html.stdout and 'data-panel="monthly"' not in html.stdout
        if view in ('home','records','orders') or view.startswith('monthly'):
            assert 'data-panel="records"' in html.stdout and 'Example' in html.stdout
        if view=='integration': assert 'module-sandbox' not in html.stdout
        if view in ('settings','backup'):
            assert f'data-panel="{view}"' in html.stdout
    with sqlite3.connect(db) as conn:
        audits=conn.execute("SELECT operator,hotel_id FROM admin_audit WHERE action='monthly_xlsx'").fetchall()
        assert audits==([('Operator',1)] if schema=='3' else [])
        assert conn.execute("SELECT value FROM settings WHERE key='auto_backup_schedule'").fetchone()==('monthly',)
    conn.close()
    print(f'{old} → {version}: {len(allowed)} OTA payloads, schema {schema} → 6, records, settings, marker, retired imports and reports, {len(views)} admin routes OK')

for old, base, schema in BASES:
    with tempfile.TemporaryDirectory() as tmp:
        upgrade(tmp, old, base, schema)