"""Exercise real SQLite, ZIP and PHP in a disposable installation (no live data)."""
import hashlib
import re
import time
import socket
import json
import os
import pathlib
import shutil
import sqlite3
import subprocess
import tempfile
import unittest
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
M = 1024**2
STORED = '20260101-101010-' + 'a'*32 + '.pdf'


def downgrade_to_schema_three(db):
    # Remove the new FK and its indexes before running real forward migrations.
    indexes = db.execute("""SELECT name FROM sqlite_master WHERE type='index'
                            AND tbl_name='bookings' AND sql LIKE '%invitation_id%'""").fetchall()
    for (name,) in indexes:
        db.execute(f'DROP INDEX "{name}"')
    db.executescript("""
        DROP TABLE party_files; DROP TABLE party_history; DROP TABLE party_forms; DROP INDEX guests_name_booking; DROP INDEX bookings_hotel_period;
        ALTER TABLE bookings DROP COLUMN invitation_id;
        DROP TABLE invitations;
        UPDATE app_meta SET value='3' WHERE key='schema_version';
    """)


class Backup(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = pathlib.Path(tmp.name)
        for src in ROOT.glob('*.php'):
            shutil.copy(src, self.root)
        self.private = self.root/'private'
        self.php('')
        self.db = sqlite3.connect(self.private/'hotel.sqlite')
        self.addCleanup(self.db.close)
        self.db.executescript("""
            INSERT INTO admins VALUES(1,'demo','dummy');
            INSERT INTO hotels(id,name,folder_key,slug,created_at) VALUES(1,'Demo','東京','demo','today');
            INSERT INTO bookings(id,hotel_id,reference,arrival,departure,guest_count,created_at)
                VALUES(1,1,'20260101-121','today','tomorrow',1,'today');
            INSERT INTO guests(id,booking_id,name,nationality,address,contact)
                VALUES(1,1,'Demo','','','');
            INSERT INTO settings VALUES('system_name','Original');
        """)
        self.file = self.private/'files'/'東京'/STORED
        self.file.parent.mkdir()

    def php(self, code, *opts):
        result = subprocess.run(['php', '-d', 'session.save_path=.', *opts, '-r',
                                 "require 'app.php';require 'backup.php';require 'auto_backup.php';"+code],
                                cwd=self.root, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr+result.stdout)
        self.assertEqual(result.stderr, '')
        return result.stdout

    def document(self, size):
        with self.file.open('wb') as f:
            f.truncate(size)
        self.db.execute("INSERT INTO files VALUES(1,1,?,'demo.pdf','application/pdf',?)", (STORED, size))
        self.db.commit()

    def make(self):
        return self.php('try{echo make_backup();}catch(RuntimeException $e){echo "blocked";}')

    def test_reject_oversize_or_inconsistent_source_before_publication(self):
        self.document(10*M+1)
        self.assertEqual(self.make(), 'blocked')
        self.db.execute('UPDATE files SET size=123')
        self.db.commit()
        self.file.write_bytes(b'short')
        self.assertEqual(self.make(), 'blocked')
        self.assertEqual(list(self.private.glob('backup-*')), [])

    def test_total_limit_before_zip_and_php_request_budget(self):
        self.document(10*M)
        for i in range(1,52):
            name = STORED.replace('a'*32, f'{i:032x}')
            os.link(self.file,self.file.with_name(name))
            self.db.execute("INSERT INTO files(guest_id,stored_name,original_name,mime,size) VALUES(1,?,'x','application/pdf',?)",(name,10*M))
        self.db.commit()
        stats = json.loads(self.php('echo json_encode(backup_capacity());', '-d','post_max_size=1M','-d','upload_max_filesize=4M'))
        self.assertGreater(stats['total'], 512*M)
        self.assertFalse(stats['ok'])
        self.assertGreater(stats['upload'],0)
        self.assertLess(stats['upload'], M)
        self.assertEqual(self.make(), 'blocked')
        self.db.execute('DELETE FROM files WHERE id>42')
        self.db.commit()
        stats = json.loads(self.php('echo json_encode(backup_capacity());'))
        self.assertTrue(stats['warn'])
        self.assertTrue(stats['ok'])

    def test_db_limit_before_zip(self):
        self.db.execute("INSERT INTO settings VALUES('padding',zeroblob(?))",(64*M,))
        self.db.commit()
        self.assertEqual(self.make(), 'blocked')

    def restore(self, path, *opts):
        return self.php('try{backup_restore_path('+json.dumps(str(path))+');echo "ok";}'
                        'catch(Throwable $e){echo $e->getMessage();}', *opts)

    def test_restore_streaming_keeps_live_audit_and_recoverable_safety_copy(self):
        self.document(2*M)
        self.db.executescript("""
            INSERT INTO admin_audit(occurred_at,admin_id,operator,action,outcome) VALUES('now',1,'demo','old','ok');
            INSERT INTO settings VALUES('padding',zeroblob(16777216));
            INSERT INTO settings VALUES('integration_secret','old');
            UPDATE bookings SET submission_hash='demo';
        """)
        path = self.make()
        self.db.executescript("""
            DELETE FROM files; DELETE FROM settings;
            UPDATE admin_audit SET action='new';
            INSERT INTO reference_counters VALUES('20260101',321);
        """)
        self.file.unlink()
        self.assertEqual(self.restore(path,'-d','memory_limit=16M'), 'ok')
        self.assertEqual(self.file.stat().st_size, 2*M)
        self.assertEqual(self.db.execute('SELECT submission_hash FROM bookings').fetchone(), ('demo',))
        self.assertEqual(self.db.execute('SELECT action FROM admin_audit').fetchall(), [('new',)])
        self.assertEqual(self.db.execute('SELECT last_number FROM reference_counters').fetchone(), (321,))
        self.assertIsNone(self.db.execute("SELECT value FROM settings WHERE key='integration_secret'").fetchone())
        safety, = (self.private/'backups').glob('before-restore-*.zip')
        self.assertEqual(self.restore(safety),'ok')
        self.assertEqual(self.db.execute('SELECT count(*) FROM files').fetchone(),(0,))

    def test_invalid_archive_has_no_side_effects(self):
        self.document(16)
        path = self.make()
        with zipfile.ZipFile(path) as archive:
            payload = {k:archive.read(k) for k in archive.namelist()}
        self.db.executescript("DELETE FROM files; UPDATE settings SET value='unchanged';")
        self.file.unlink()
        for name, data in [('manifest.json',b'x'*(M+1)),('../x',b'x'),('files/1/東京/'+STORED,b'x'),
                           ('files/2/東京/'+STORED,b'x')]:
            with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
                for k,v in (payload|{name:data}).items():
                    z.writestr(k,v)
            self.assertNotEqual(self.restore(path),'ok')
            self.assertFalse(self.file.exists())
            self.assertEqual(self.db.execute('SELECT value FROM settings').fetchone(),('unchanged',))
            self.assertFalse((self.private/'backups').exists())

    def test_rotation_keeps_valid_copy_when_newer_is_corrupt(self):
        self.db.executescript("INSERT INTO settings VALUES('auto_backup_schedule','daily'),('auto_backup_retention','1');")
        self.assertEqual(self.php('echo (int)run_auto_backup();'), '1')
        folder = self.private/'backups'
        valid, = folder.glob('auto-*.zip')
        invalid = folder/'auto-29990101-010101-123456.zip'
        invalid.write_bytes(b'corrupt')
        self.php('trim_auto_backups();')
        self.assertTrue(valid.is_file())
        self.assertEqual(self.restore(valid),'ok')

    def test_failed_auto_does_not_advance_period_or_replace_backup(self):
        self.db.executescript("INSERT INTO settings VALUES('auto_backup_schedule','daily'),('auto_backup_retention','1');")
        self.assertEqual(self.php('echo (int)run_auto_backup();'),'1')
        folder = self.private/'backups'
        initial, = folder.glob('auto-*.zip')
        self.db.execute("DELETE FROM settings WHERE key='auto_backup_last_period'")
        self.db.commit()
        self.document(10*M+1)
        cli = subprocess.run(['php','-d','session.save_path=.','maintenance.php'],cwd=self.root,capture_output=True,text=True)
        self.assertEqual(cli.returncode,1)
        self.assertIn('failed', (cli.stdout+cli.stderr).lower())
        self.assertIsNone(self.db.execute("SELECT value FROM settings WHERE key='auto_backup_last_period'").fetchone())
        self.assertEqual(list(folder.glob('auto-*.zip')),[initial])

    def legacy_hbk(self, path, password):
        # Historical v1 writer lives ONLY in tests, independent of the production reader.
        return pathlib.Path(self.php('$path='+json.dumps(str(path))+';$password='+json.dumps(password)+";"+r"""
            $salt=random_bytes(16);
            $key=sodium_crypto_pwhash(32,$password,$salt,2,67108864,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $magic="HOTELV3\x01";
            $output=backup_temp();file_put_contents($output,$magic.$salt.$header);
            $raw=file_get_contents($path);
            foreach(str_split($raw,1048576) as $i=>$frame){
                $tag=(($i+1)*1048576>=strlen($raw))?3:0;
                file_put_contents($output,sodium_crypto_secretstream_xchacha20poly1305_push($state,$frame,$magic,$tag),FILE_APPEND);
            }
            echo $output;
        """))

    def test_authenticated_envelope(self):
        if not self.php('echo (int)extension_loaded("sodium");')=='1':
            self.skipTest('Optional PHP Sodium extension not installed')
        self.document(2*M)
        self.file.write_bytes(os.urandom(2*M))
        path = self.make()
        encrypted = self.legacy_hbk(path,'long passphrase 1')
        data = encrypted.read_bytes()
        self.assertNotIn(b'hotel.sqlite',data)
        def unlock(password):
            return self.php('try{echo backup_decrypt('+json.dumps(str(encrypted))+','+json.dumps(password)+');}'
                            'catch(RuntimeException $e){echo "invalid";}')
        self.assertEqual(pathlib.Path(unlock('long passphrase 1')).read_bytes(),pathlib.Path(path).read_bytes())
        existing = list(self.private.glob('bk-*'))
        self.assertEqual(unlock('wrong password'), 'invalid')
        for bad in (data[:-1],data+b'X',data[:123]+bytes([data[123]^1])+data[124:],data[:4]):
            encrypted.write_bytes(bad)
            self.assertEqual(unlock('long passphrase 1'), 'invalid')
        self.assertCountEqual(self.private.glob('bk-*'),existing)

    def test_auto_refuses_symlink_destination(self):
        self.db.execute("INSERT INTO settings VALUES('auto_backup_schedule','daily')")
        self.db.commit()
        (self.private/'backups').symlink_to(self.root,target_is_directory=True)
        result = subprocess.run(['php','-d','session.save_path=.','maintenance.php'],cwd=self.root,capture_output=True)
        self.assertEqual(result.returncode,1)
        self.assertFalse(list(self.root.glob('auto-*.zip')))

    def server(self):
        sid = self.php('$_SESSION["csrf"]="test";$_SESSION["admin_id"]=1;$_SESSION["auth_stamp"]="dummy";echo session_id();')
        shutil.copytree(ROOT/"assets",self.root/"assets")
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            addr = '127.0.0.1:'+str(sock.getsockname()[1])
        server = subprocess.Popen(['php','-d','session.save_path=.','-d','upload_tmp_dir=.',
            '-d','upload_max_filesize=512K','-d','post_max_size=640K','-S',addr],cwd=self.root,
            stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait,5)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',int(addr.split(':')[1])),.1):
                    break
            except OSError:
                time.sleep(.02)
        self.url, self.sid = 'http://'+addr, sid
        def request(action='',data=None,**fields):
            args = ['curl','-sS','--noproxy','*','-b','hotel_v3='+sid,'--max-time','15','http://'+addr+'/admin.php?view=backup&lang=en']
            if action:
                for k,v in dict(action='backup_extra_'+action,csrf='test',**fields).items():
                    args += ['--form-string',f'{k}={v}']
            if data is not None:
                args += ['-F','backup=@-;filename=data.bin']
            return subprocess.check_output(args,input=data)
        return request

    def test_http_legacy_split_encrypted_chunked_restore(self):
        if self.php('echo (int)extension_loaded("sodium");')!='1':
            self.skipTest('Optional PHP Sodium extension not installed')
        self.document(2*M)
        raw = os.urandom(2*M)
        self.file.write_bytes(raw)
        req = self.server()
        self.assertIn(b'backup_extra_create',req())
        password = 'test passphrase 9'
        data = self.legacy_hbk(self.make(),password).read_bytes()
        digest = hashlib.sha256(data).hexdigest()
        self.assertNotIn(raw[:32],data)
        self.db.executescript("DELETE FROM files; UPDATE settings SET value='changed';")
        self.file.unlink()
        def stage(digest):
            key = ''
            for offset in range(0,len(data),512*1024):
                chunk = data[offset:offset+512*1024]
                reply = req('chunk',chunk,offset=offset,total=len(data),sha256=digest,id=key)
                if not reply.startswith(b'{'):
                    return ''
                result = json.loads(reply)
                self.assertEqual(result['offset'],offset+len(chunk))
                key = result['id']
            return key
        before_chunks = self.db.execute('SELECT COUNT(*) FROM admin_audit').fetchone()
        self.assertFalse(stage('0'*64))
        key = stage(digest)
        self.assertTrue(key)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM admin_audit').fetchone(),before_chunks)
        req('check',id=key,passphrase='incorrect')
        self.assertNotIn(b'backup_extra_restore',req())
        req('check',id=key,passphrase=password)
        self.assertIn(b'backup_extra_restore',req())
        self.assertFalse(self.file.exists())
        req('restore',id=key,passphrase=password,confirm=1)
        self.assertEqual(self.file.read_bytes(),raw)
        self.assertFalse(list(self.private.glob('transfer-*')))

    @unittest.skipUnless(os.getenv('BACKUP_CHROME'), 'Optional browser: set BACKUP_CHROME and NODE_PATH for playwright-core')
    def test_browser_split_and_preflight(self):
        self.document(2*M)
        self.file.write_bytes(os.urandom(2*M))
        self.server()
        if self.php('echo (int)extension_loaded("sodium");')=='1':
            data=self.legacy_hbk(self.make(),'archived passphrase').read_bytes()
            digest=hashlib.sha256(data).hexdigest()
            for i in range(3):
                (self.root/f'hotel-{digest}.hbk.{i+1:04d}-of-0003').write_bytes(data[i*M:(i+1)*M])
        script = r"""
        const {chromium}=require('playwright-core'),fs=require('fs');
        (async()=>{
          const browser=await chromium.launch({executablePath:process.env.BACKUP_CHROME});
          try {
            const page=await browser.newPage();
            page.setDefaultTimeout(6000);
            const url=process.argv[2];
            await page.context().addCookies([{name:'hotel_v3',value:process.argv[3],url}]);
            await page.goto(url+'/admin.php?view=backup&lang=en');
            if(await page.locator('[name=encrypt],[name=repeat]').count())throw Error('legacy writer');
            await page.selectOption('[name=volume]','1');
            await page.locator('button',{hasText:'Create backup'}).click();
            const paths=[];
            for(const i of [3,2,1]){
              const [file]=await Promise.all([page.waitForEvent('download'),page.click(`button[name=index][value="${i}"]`)]);
              const path=file.suggestedFilename();await file.saveAs(path);paths.push(path);
            }
            await page.setInputFiles('#backup-upload input[type=file]',paths.slice(1));
            await page.click('#backup-upload button');
            await page.locator('output',{hasText:'Upload failed'}).waitFor();
            await page.setInputFiles('#backup-upload input[type=file]',paths);
            await page.click('#backup-upload button');
            await page.locator('h3',{hasText:'Checked, not yet restored'}).waitFor();
            const legacy=fs.readdirSync('.').filter(n=>n.includes('.hbk.')).reverse();
            if(legacy.length){
              await page.setInputFiles('#backup-upload input[type=file]',legacy);
              await page.click('#backup-upload summary');
              await page.fill('#backup-upload input[name=passphrase]','archived passphrase');
              await page.click('#backup-upload button');
              await page.fill('#backup-transfer input[name=passphrase]','archived passphrase');
              await page.check('#backup-transfer input[name=confirm]');
              await Promise.all([page.waitForURL('**/admin.php'),page.click('#backup-transfer button.danger')]);
            }
          } finally {await browser.close()}
        })().catch(e=>{console.error(e);process.exitCode=1});
        """
        result = subprocess.run(['node','-',self.url,self.sid],cwd=self.root,input=script,text=True,capture_output=True,timeout=30)
        self.assertEqual(result.returncode,0,result.stderr)

    def test_restore_refuses_active_destination_sync(self):
        archive=self.make()
        self.db.executescript("UPDATE settings SET value='Local';")
        with tempfile.TemporaryDirectory() as secrets:
            setup='putenv('+json.dumps('ARASHI_SECRET_DIR='+secrets)+');require_once "integration.php";require_once "hostex.php";'
            result=self.php(setup+'hx_store(["enabled"=>true,"token"=>"synthetic"]);'
                            'try{backup_restore_path('+json.dumps(archive)+');echo "ok";}catch(Throwable $e){echo $e->getMessage();}')
            self.assertIn('Hostex',result)
            self.assertEqual(self.php('echo setting("system_name");'),'Local')

    def test_manual_history_delete_confirmation_and_preview(self):
        self.document(4)
        req=self.server()
        self.assertNotIn(b'name="encrypt"',req())
        req('now')
        archive,=(self.private/'backups').glob('manual-*.zip')
        self.assertTrue(zipfile.is_zipfile(archive))
        self.assertEqual(req('saved_download',saved=archive.name),archive.read_bytes())
        req('saved_check',saved=archive.name)
        page=req()
        with zipfile.ZipFile(archive) as z:
            manifest=json.loads(z.read('manifest.json'))
        for expected in ('Hotels: 1','Records: 1','Documents: 1',manifest['created_at'],manifest['app_version'],'Verified'):
            self.assertIn(expected.encode(),page)
        req('saved_delete',saved=archive.name)
        req('saved_delete',saved='../hotel.sqlite',confirm_delete='1')
        self.assertTrue(archive.exists())
        self.assertTrue((self.private/'hotel.sqlite').exists())
        req('saved_delete',saved=archive.name,confirm_delete='1')
        self.assertFalse(archive.exists())
        self.assertNotIn(archive.name.encode(),req())

    def test_pre_restore_zip_can_be_downloaded_and_restored_from_server(self):
        archive = self.make()
        self.db.executescript("UPDATE settings SET value='Before';")
        self.assertEqual(self.restore(archive),'ok')
        before, = (self.private/'backups').glob('before-restore-*.zip')
        req = self.server()
        self.assertIn(before.name.encode(),req())
        self.assertNotEqual(req('saved_download',saved='../hotel.sqlite')[:6],b'SQLite')
        self.assertEqual(req('saved_download',saved=before.name),before.read_bytes())
        req('saved_check',saved=before.name)
        page = req()
        self.assertIn(b'backup_extra_restore',page)
        key = re.search(rb'name="id" value="([a-f0-9]{32})"',page)[1].decode()
        req('restore',id=key,confirm=1)
        self.assertTrue(before.exists())
        self.assertEqual(self.db.execute("SELECT value FROM settings WHERE key='system_name'").fetchone(),('Before',))

    def test_old_v3_migration_and_unknown_tables(self):
        path = self.make()
        with zipfile.ZipFile(path) as z:
            manifest = json.loads(z.read('manifest.json'))
            previous = self.root/'previous.sqlite'
            previous.write_bytes(z.read('hotel.sqlite'))
        old = sqlite3.connect(previous)
        self.addCleanup(old.close)
        downgrade_to_schema_three(old)
        old.executescript("""
            DROP INDEX bookings_checkout; DROP INDEX IF EXISTS outbox_created;
            DROP TABLE admin_audit; ALTER TABLE bookings DROP COLUMN submission_hash;
            UPDATE app_meta SET value='2' WHERE key='schema_version';
            UPDATE settings SET value='Legacy';
        """)
        manifest['schema_version'] = 2
        def repack():
            with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
                z.writestr('manifest.json',json.dumps(manifest))
                z.write(previous,'hotel.sqlite')
        repack()
        self.assertEqual(self.restore(path),'ok')
        self.assertEqual(self.db.execute('SELECT submission_hash FROM bookings').fetchone(),(None,))
        self.assertEqual(self.db.execute('SELECT value FROM settings').fetchone(),('Legacy',))
        old.executescript('CREATE TABLE unknown(name TEXT);')
        repack()
        self.assertNotEqual(self.restore(path),'ok')

    def test_expanded_zip_budgets_and_file_conflict(self):
        self.document(11)
        path = self.make()
        self.file.write_bytes(b'B'*11)
        self.db.executescript("UPDATE settings SET value='Keep';")
        self.assertNotEqual(self.restore(path),'ok')
        self.assertEqual(self.file.read_bytes(),b'B'*11)
        with zipfile.ZipFile(path) as z:
            manifest = z.read('manifest.json')
            snapshot = z.read('hotel.sqlite')
        with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
            z.writestr('manifest.json',manifest)
            with z.open('hotel.sqlite','w') as item:
                item.write(snapshot)
                for _ in range(64):
                    item.write(bytes(M))
        self.assertNotEqual(self.restore(path,'-d','memory_limit=16M'),'ok')
        self.assertEqual(self.db.execute('SELECT value FROM settings').fetchone(),('Keep',))
        self.assertFalse(list(self.private.glob('bk-*.sqlite')))

    def test_preflight_detects_conflicts_before_claiming_ready(self):
        self.document(11)
        zip_bytes = pathlib.Path(self.make()).read_bytes()
        self.file.write_bytes(b'B'*11)
        req = self.server()
        packet = json.loads(req('chunk',zip_bytes,offset=0,total=len(zip_bytes),id=''))
        req('check',id=packet['id'])
        self.assertFalse(b'backup_extra_restore' in req())
        self.assertFalse((self.private/'backups').exists())

    def test_budget_warning_localized_and_expired_transfer_cleanup(self):
        self.document(M)
        for lang, label in [('zh','分块上传'),('en','chunked upload'),('ja','分割送信')]:
            panel = self.php('$lang="'+lang+'";backup_panel();','-d','upload_max_filesize=512K')
            self.assertIn(label,panel.split('</section>')[0])
        req = self.server()
        req('create',volume=1,encrypt=0)
        path, = self.private.glob('transfer-*')
        os.utime(path,(1,1))
        self.php('backup_gc();')
        self.assertFalse(path.exists())

    def test_real_single_download_no_silent_downgrade(self):
        req = self.server()
        plain = req('create',volume=0)
        self.assertEqual(plain[:2],b'PK')
        password = 'a temporary password'
        mismatch = req('create',volume=0,encrypt=1,passphrase=password,repeat='other')
        self.assertNotIn(password.encode(),mismatch)
        self.assertNotEqual(mismatch[:2],b'PK')
        if self.php('echo (int)extension_loaded("sodium");')=='1':
            encrypted = req('create',volume=0,encrypt=1,passphrase=password,repeat=password)
            self.assertFalse(encrypted.startswith((b'HOTELV3',b'PK')))
        self.assertFalse(list(self.private.glob('bk-*')))
        self.assertFalse(list(self.private.glob('transfer-*')))
        self.db.executescript("UPDATE settings SET value='Changed';")
        response = subprocess.check_output(['curl','-sS','--noproxy','*','-b','hotel_v3='+self.sid,
            '-F','action=restore_backup','-F','csrf=test','-F','backup=@-;filename=demo.zip',
            self.url+'/admin.php?view=backup'],input=plain)
        self.assertEqual(response,b'')
        self.assertEqual(self.db.execute("SELECT value FROM settings WHERE key='system_name'").fetchone(),('Changed',))
        self.assertIn(b'backup_extra_restore',req())

    def test_zip_directory_exact_expansion_limit(self):
        # Real highly compressible ZIP, no 512 MiB RAM allocation or extraction.
        arc = self.root/'boundary.zip'
        with zipfile.ZipFile(arc,'w',zipfile.ZIP_DEFLATED) as z:
            z.writestr('manifest.json',b'{}')
            z.writestr('hotel.sqlite',bytes(2*M-2))
            doc = bytes(10*M)
            for i in range(51):
                z.writestr(f'files/{i+1}/test/{STORED}',doc)
        def expanded():
            return self.php('$z=new ZipArchive();$z->open("boundary.zip");try{echo backup_entries($z);}'
                            'catch(RuntimeException $e){echo "blocked";}','-d','memory_limit=16M')
        self.assertEqual(expanded(),str(512*M))
        with zipfile.ZipFile(arc,'a') as z:
            z.writestr('files/52/test/'+STORED,b'x')
        self.assertEqual(expanded(),'blocked')


if __name__ == '__main__':
    unittest.main()