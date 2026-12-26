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

BASE = '5182f29560678fa745de84c8f046f90f933d8a80'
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
    assert {'desk.php','orders.php','monthly.php','languages.php','assets/desk.css'} <= allowed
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
        for table in ('hotels','bookings','guests','admins','files','admin_audit'):
            assert db.execute('SELECT count(*) FROM '+table).fetchone()==(0,)
        assert db.execute('PRAGMA integrity_check').fetchone()==('ok',)
    db.close()
    print(f'Fresh installation {version}: {len(expected)} files, setup screen and empty database OK')
with tempfile.TemporaryDirectory() as tmp:
    previous = subprocess.check_output(['git','archive','--format=zip',BASE,'hotel-v3'],cwd=ROOT)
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
          INSERT INTO settings VALUES('default_hotel_id','1'),('integration_api','1');
          INSERT INTO admins VALUES(1,'Operator','example');
          INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at) VALUES('Example',1,'2027-01-02T15:00','2027-01-03T10:00',1,'');
          INSERT INTO guests(booking_id,name,nationality,address,contact) VALUES(1,'Demo','Japan','Sample','Example');");
        require 'integration.php';integration_emit('registration.created',1);
        $_SESSION=['admin_id'=>1,'auth_stamp'=>'example','csrf'=>'demo'];
        """)=='3.1.8'
    db = site/'private/hotel.sqlite'
    with sqlite3.connect(db) as conn:
        assert conn.execute("select value from app_meta where key='schema_version'").fetchone()==('2',)
    conn.close()
    marker=site/'private/files/sample/marker'
    marker.parent.mkdir(parents=True, exist_ok=True)
    marker.write_bytes(b'Example attachment marker')
    before=hashlib.sha256(db.read_bytes()).digest()
    # Pass filenames through argv-independent PHP string literals.
    manifest_path=json.dumps(str(OUT/'latest.json'))
    archive_path=json.dumps(str(package))
    assert php(f"$feed=parse_update_feed(file_get_contents({manifest_path}));stage_update_zip({archive_path},$feed);echo install_pending_update();")==version
    assert hashlib.sha256(db.read_bytes()).digest()==before
    assert php("echo APP_VERSION;")==version
    assert marker.read_bytes()==b'Example attachment marker'
    with sqlite3.connect(db) as conn:
        assert conn.execute('PRAGMA integrity_check').fetchone()==('ok',)
        assert not conn.execute('PRAGMA foreign_key_check').fetchall()
        assert conn.execute("select value from app_meta where key='schema_version'").fetchone()==('3',)
        assert conn.execute('select reference,submission_hash from bookings').fetchone()==('Example',None)
        assert conn.execute('select name from guests').fetchone()==('Demo',)
        assert conn.execute('select count(*) from integration_changes').fetchone()==(1,)
        assert conn.execute("select value from settings where key='integration_api'").fetchone()==('1',)
        assert conn.execute('select count(*) from integration_outbox').fetchone()==(0,)
    conn.close()
    assert len(list((site/'private/migration-snapshots').glob('schema-2-*.sqlite')))==1
    for name in allowed:
        assert (site/name).read_bytes()==(ROOT/'hotel-v3'/name).read_bytes(),name
    for view in ('home','records','monthly','orders','backup','audit','integration'):
        html=subprocess.run(['php','-d','session.save_path='+tmp,'-r',
             "session_id('upgrade');$_SERVER['REQUEST_METHOD']='GET';$_SERVER['SCRIPT_NAME']='admin.php';$_GET=['view'=>'"+view+"'];require 'admin.php';"],cwd=site,capture_output=True,text=True)
        assert html.returncode==0 and not html.stderr and 'admin-toolbar' in html.stdout and 'card login' not in html.stdout, (view,html.stderr[:400])
print(f'3.1.8 → {version}: {len(allowed)} OTA payloads, schema 2 → 3, snapshot, records, settings, marker, 7 admin views OK')
