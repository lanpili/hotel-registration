import json, subprocess, unittest, zipfile
from urllib.request import Request, urlopen
from urllib.error import HTTPError
import test_progress_sync, test_backup


class Attendance(test_progress_sync.test_guest.Site):


    Progress = test_progress_sync.Progress
    worker, queue, scan, order, book = Progress.worker, Progress.queue, Progress.scan, Progress.order, Progress.book

    def setUp(self):
        # Run the shared synthetic Hostex fixture on its native test class.
        site = self.Progress()
        self.addCleanup(site.doCleanups)
        site.setUp()
        for name in ('root','db','url','log','remote','flags'):
            setattr(self,name,getattr(site,name))

    def php(self, code):
        return subprocess.check_output(['php','-r',"require 'app.php';require_once 'attendance.php';"+code], cwd=self.root, text=True)


    def test_scoped_api(self):
        import tempfile
        secret=tempfile.TemporaryDirectory()
        self.addCleanup(secret.cleanup)
        self.assertTrue((self.root/'attendance_api.php').exists(), 'missing endpoint')
        setup="putenv('ARASHI_SECRET_DIR="+secret.name+"');"
        (self.root/'test.php').write_text("<?php "+setup+"$_SERVER['HTTPS']='on';require 'attendance_api.php';")
        (self.root/'relay.php').write_text("""<?php function relay_registration(int $id):void {
            file_put_contents('events',json_encode(attendance_count($id)).';',FILE_APPEND);
        }""")
        self.flags.write_text('{}')
        self.db.executescript("""INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
            VALUES(2,'hostex','S','secretABCdef1234','2099-01-01','2099-01-03',3,4102444800);""")
        self.book(2)
        key=self.php(setup+"require 'integration.php';attendance_init($db);echo attendance_issue(2,1);")
        def request(status, data=None, hotel=2, auth=key):
            req=Request(self.url+'test.php'+('' if data else '?hotel_id=%s&stay_code=S'%hotel),
                        None if not data else json.dumps(data).encode(),
                        {'Content-Type':'application/json','Authorization':'Bearer '+auth})
            try:
                res=urlopen(req,timeout=5)
            except HTTPError as exc:
                res=exc
            with res:
                body=res.read()
                self.assertEqual(res.status,status,body)
                return json.loads(body)
        request(401,auth='unrelated')
        request(403,hotel=1)
        first=request(200)
        self.assertNotIn('binding',first)
        confirm=dict(first,action='confirm',reason='guest agreed',guest_agreed=True)
        for invalid in [dict(guest_agreed=False),dict(guest_agreed=1),dict(reason=' '),dict(guest_agreed='true')]:
            request(422,dict(confirm,**invalid))
        request(409,dict(confirm,registered=1))
        request(409,dict(confirm,expected=5))
        request(422,dict(confirm,actual_count=1))
        request(409,dict(confirm,invitation_id=2))
        request(403,dict(confirm,hotel_id=1))
        active=request(200,confirm)
        self.assertEqual((active['confirmed'],active['expected'],active['registered'],active['remaining']),(2,3,2,0))
        request(409,confirm)
        request(409,dict(confirm,revision=active['revision']))
        revoked=request(200,dict(active,action='revoke',reason='changed'))
        self.assertEqual((revoked['confirmed'],revoked['remaining']),(None,1))
        request(409,confirm)
        self.assertEqual((self.root/'events').read_text(),'2;null;')
        self.assertEqual(self.db.execute('SELECT guest_agreed FROM attendance_log ORDER BY id').fetchall(),[(1,),(0,)])
        self.assertEqual(self.db.execute('SELECT generation FROM hostex_dirty').fetchone(),(2,))
        request(200,dict(confirm,revision=revoked['revision']))
        self.php("$db->exec('UPDATE invitations SET guest_count=4,revision=revision+1');")
        self.assertIsNone(request(200)['confirmed'])
        self.db.executescript("UPDATE invitations SET status='cancelled';")
        request(404)
        self.db.executescript('UPDATE attendance_keys SET revoked_at=1;')
        request(401)

    def test_confirm(self):
        self.worker()
        self.book(2)
        self.assertTrue((self.root/'attendance.php').exists(), 'attendance module missing')
        self.php("attendance_init($db);$db->exec('BEGIN IMMEDIATE');$s=attendance_snapshot(2,'S');attendance_change($s+['action'=>'confirm','guest_agreed'=>true,'reason'=>'agreed'],'admin:1');$db->exec('COMMIT');")
        self.scan()
        f=self.order()['custom_fields']
        self.assertEqual((f['registration_status'],f['registration_progress'],f['registration_remaining']),('complete','2/3','0'))
        self.log.unlink()
        self.scan()
        self.assertFalse(self.log.exists())
        self.assertEqual(self.php('echo attendance_count(1);'),'2')
        self.php("$db->exec('UPDATE bookings SET guest_count=1;UPDATE bookings SET guest_count=2');")
        self.assertEqual(self.php('echo json_encode(attendance_count(1));'),'null')

    def test_relay_after_commit(self):
        self.worker()
        self.flags.write_text('{}')
        self.book(2)
        (self.root/'relay.php').write_text("""<?php function relay_registration(int $id):void {
            $other=new SQLite3(DB_FILE);
            file_put_contents('events',$id.':'.$other->querySingle('SELECT guest_count FROM bookings').';',FILE_APPEND);
        }""")
        self.php("$db->exec('BEGIN;UPDATE bookings SET guest_count=1;ROLLBACK');")
        events=self.root/'events'
        self.assertFalse(events.exists())
        self.php("$db->exec('BEGIN;UPDATE bookings SET guest_count=1;COMMIT');")
        self.assertEqual(events.read_text(),'1:1;')


class AttendanceBackup(unittest.TestCase):
    setUp, php, make, restore = (test_backup.Backup.setUp, test_backup.Backup.php,
                                test_backup.Backup.make, test_backup.Backup.restore)

    def test_confirmation_is_local(self):
        self.db.executescript("""
            INSERT INTO invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
            VALUES(1,1,'hostex','S','secretABCdef1234','2099-01-01','2099-01-03',2,4102444800);
            UPDATE bookings SET invitation_id=1;
        """)
        self.php("""require_once 'attendance.php';attendance_init($db);
            $db->exec("INSERT INTO attendance_keys VALUES('sample-grant',1,1,0,NULL,NULL);BEGIN IMMEDIATE");
            attendance_change(attendance_snapshot(1,'S')+['action'=>'confirm','guest_agreed'=>true,'reason'=>'private-agreement'],'admin:1');
            $db->exec('COMMIT');""")
        archive=self.make()
        with zipfile.ZipFile(archive) as z:
            snapshot=z.read('hotel.sqlite')
            for term in (b'private-agreement',b'sample-grant',b'attendance_log'):
                self.assertFalse(term in snapshot)
        self.assertEqual(self.restore(archive),'ok')
        self.assertEqual(self.php("require_once 'attendance.php';echo json_encode(attendance_count(1));"),'null')
        self.assertEqual(self.db.execute('SELECT count(*) FROM attendance_keys WHERE revoked_at IS NULL').fetchone(),(0,))
        self.assertEqual(self.db.execute("SELECT count(*) FROM attendance_log WHERE action='confirm'").fetchone(),(1,))


class Admin(unittest.TestCase):
    import test_desk
    setUp, php, get = test_desk.Desk.setUp, test_desk.Desk.php, test_desk.Desk.get

    def test_issue_disable(self):
        import tempfile, os, re
        from unittest.mock import patch
        view='view=integration&lang=en'
        with tempfile.TemporaryDirectory() as private, patch.dict(os.environ,ARASHI_SECRET_DIR=private):
            self.get(view,dict(action='attendance_issue',csrf='demo',hotel_id='1'))
            token=re.search(r'at_([a-f0-9]{32})\.[a-f0-9]{64}',self.get(view))
            self.assertTrue(token)
            self.assertNotIn(token[0],self.get(view))
            self.assertFalse(token[0].encode() in (self.site/'private/hotel.sqlite').read_bytes())
            self.get(view,dict(action='attendance_disable',csrf='demo',hotel_id='1',key_id=token[1]))
            self.assertEqual(self.db.execute('SELECT revoked_by FROM attendance_keys').fetchone(),(1,))
            self.assertFalse(os.path.exists(private+'/attendance-'+token[1]))

    def test_form(self):
        import re
        self.db.executescript("""INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
            VALUES(1,'hostex','S','secretABCdef1234','2099-01-01','2099-01-03',3,4102444800);
            INSERT INTO bookings(reference,hotel_id,arrival,departure,guest_count,created_at,invitation_id)
            VALUES('Example',1,'2099-01-01T15:00','2099-01-03T10:00',2,'',1);""")
        view='view=integration&lang=en'
        page=self.get(view)
        self.assertTrue('attendance_confirm' in page)
        self.assertNotIn('secretABCdef1234',page)
        def submit(action,page,agreed='1'):
            rev=re.search('name="revision" value="([a-f0-9]{64})"',page)[1]
            self.get(view,dict(csrf='demo',action='attendance_'+action,hotel_id='1',invitation_id='1',
                               registered='2',stay_code='S',revision=rev,guest_agreed=agreed,reason='explicit agreement'))
        self.allow_rejection=True
        submit('confirm',page,'0')
        self.assertEqual(self.db.execute('SELECT count(*) FROM attendance_log').fetchone(),(0,))
        submit('confirm',page)
        page=self.get(view)
        self.assertTrue('attendance_revoke' in page)
        submit('revoke',page,'0')
        self.assertEqual(self.db.execute('SELECT actor,action FROM attendance_log ORDER BY id').fetchall(),
                         [('admin:1','confirm'),('admin:1','revoke')])
