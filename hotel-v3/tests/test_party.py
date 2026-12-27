"""End-to-end party registration checks. Only disposable sites and synthetic documents."""
import json
import re
import subprocess
from urllib.error import HTTPError
from urllib.request import urlopen

import test_guest


class Party(test_guest.Site):
    def sql(self, sql, args=()):
        return self.db.execute(sql, args).fetchall()

    def php(self, code):
        return subprocess.check_output(['php', '-d', 'session.save_path='+str(self.root), '-r',
            "session_id('partytest');require 'app.php';" + code], cwd=self.root, text=True)

    def test_schema(self):
        self.assertEqual(self.php('echo APP_VERSION, ":", APP_SCHEMA_VERSION;'), '4.2.4:6')
        self.assertTrue({'party_forms', 'party_files', 'party_history'} <=
                        {x[0] for x in self.sql("SELECT name FROM sqlite_master WHERE type='table'")})
        self.assertIn('party_mode', [x[1] for x in self.sql('PRAGMA table_info(invitations)')])
        self.assertEqual(self.sql('PRAGMA foreign_key_check'), [])

    def link(self):
        self.db.executescript("""
          INSERT INTO invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at,party_mode)
            VALUES (42,1,'hostex','demo-order','demo123456789012','2020-01-08','2099-01-11',2,4102444800,1);
        """)
        self.url42=self.url+'index.php?lang=en&r=demo123456789012'

    def payload(self, final=False):
        with urlopen(self.url42,timeout=4) as page:
            html=page.read().decode()
        keys=dict(re.findall(r'name="(reference|form_issued_at|form_signature|r|party_version)" value="([a-zA-Z0-9_-]+)"',html))
        self.assertEqual(len(keys),5)
        return dict(self.data, **keys, action='party_submit' if final else 'party_save')

    def test_prefill(self):
        self.link()
        self.assertEqual(self.php("echo function_exists('party_view')?'ready':'not ready';"),'ready')
        data=self.payload()
        self.assertEqual(data['party_version'],'0')
        with urlopen(self.url42) as page:
            doc=page.read().decode()
            self.assertIn('2020-01-08T16:00',doc)
            self.assertIn('2099-01-11T11:00',doc)
            self.assertIn('no-store',page.headers['Cache-Control'])
            self.assertNotIn('demo-order',doc)

    def test_partial_append_and_stale_tab(self):
        self.link()
        a=self.payload(); stale=self.payload()
        a.update(guest_count='2', **{'guests[0][passport]':'TEST9876','guests[0][address]':'', 'guests[1][name]':'Baby'})
        code,saved=self.post(a,test_guest.PDF)
        self.assertEqual(code,200,saved)
        self.assertEqual(saved['view']['guests'][0]['saved_files'],1)
        self.assertEqual(saved['view']['guests'][1]['name'],'Baby')
        self.assertEqual(self.post(a,test_guest.PDF),(code,saved))
        self.assertEqual(self.post(stale,test_guest.PDF)[0],409)
        self.assertEqual(self.post(dict(a,remarks='reused'),test_guest.PDF)[0],409)
        with urlopen(self.url42) as page: doc=page.read().decode()
        for avoid in ['TEST9876','demo.pdf','Fake A','demo-order']:
            self.assertNotIn(avoid,doc+str(saved))
        self.assertIn('Baby',doc)
        with urlopen(self.page_url) as page:self.assertNotIn('Baby',page.read().decode())
        b=self.payload()
        pdf2=test_guest.PDF.replace(b'Fake A',b'Fake B')
        retry=self.post(b,pdf2)
        self.assertEqual(retry[0],200,retry)
        self.assertEqual(self.post(b,pdf2),retry)
        self.assertEqual(self.sql('SELECT slot FROM party_files ORDER BY id'),[(0,),(0,)])
        self.assertEqual({p.read_bytes() for p in self.root.glob('private/files/one/*')},{test_guest.PDF,pdf2})
        self.assertEqual(self.sql('SELECT version FROM party_history ORDER BY version'),[(1,),(2,)])
        self.assertEqual(self.php('echo invitation_progress(42);'),'0')
        for table in ('bookings','guests','integration_changes','hostex_dirty'):
            self.assertFalse(self.sql('SELECT * FROM '+table))
        change=dict(self.payload(),upload_count='0',**{'guests[0][passport_mode]':'domestic'})
        self.assertFalse(self.post(change)[1]['ok'])
        self.assertFalse(self.post(dict(b,action='invalid'))[1]['ok'])
        self.assertFalse(self.post(dict(self.data,action='party_save'),test_guest.PDF)[1]['ok'])
        self.assertEqual(self.sql('SELECT count(*) FROM party_files'),[(2,)])

    def as_domestic(self, data, name='Only Demo'):
        return dict(data,upload_count='0',**{'guests[0][passport_mode]':'domestic','guests[0][name]':name})

    def test_finalize_preserves_files_and_locks(self):
        self.link()
        self.db.executescript("INSERT INTO settings VALUES('default_room_1','Room 1');")
        a=self.payload();a['guests[0][passport]']='MASK12345'
        self.assertTrue(self.post(a,test_guest.PDF)[1]['ok'])
        ref=self.sql('SELECT reference FROM party_forms')[0][0]
        old=self.payload()
        post=dict(self.payload(True),upload_count='0')
        self.assertEqual(self.post(dict(post,guest_count='2'))[0],422)
        code,saved=self.post(post)
        self.assertEqual(code,200,saved)
        self.assertEqual(saved,{'ok':True,'reference':ref,'party':{'done':1,'left':0,'total':1}})
        self.assertEqual(self.post(post),(code,saved))
        self.assertEqual(self.post(old,test_guest.PDF)[0],409)
        self.assertEqual(self.post(dict(post,remarks='changed'))[0],409)
        self.assertEqual(self.sql('SELECT locked,version,submitted_total FROM party_forms'),[(1,2,1)])
        self.assertEqual(self.sql('SELECT room,remarks,guest_count FROM bookings'),[('Room 1','',1)])
        self.assertEqual(self.sql('SELECT passport FROM guests'),[('MASK12345',)])
        self.assertEqual(self.sql('SELECT slot FROM party_files'),[])
        self.assert_one()
        with urlopen(self.url42) as result:
            doc=result.read().decode()
        for text in ('Demo One','Demo Phone','Demo Address','MASK12345','demo.pdf','name="party_version"','id="registration"'):
            self.assertNotIn(text,doc)
        self.assertEqual(self.php('echo invitation_progress(42),":",party_progress_total(42,2);'),'1:1')

    def admin_start(self):
        self.db.executescript("INSERT INTO admins(id,username,password_hash) VALUES(1,'Operator','example');")
        self.php("$_SESSION=['admin_id'=>1,'auth_stamp'=>'example','csrf'=>'demo','admin_hotel_id'=>1];")

    def admin_request(self, action='', **options):
        post=dict(csrf='demo',id='1',hotel_id='1',invitation_id='42',action=action)
        if action:
            post['party_version']=str(self.sql('SELECT version FROM party_forms')[0][0])
            post.update(options)
        from urllib.request import Request
        from urllib.parse import urlencode
        req=Request(self.url+'admin.php?view=records&hotel_id=1&lang=en',
                    urlencode(post).encode() if action else None,headers={'Cookie':'hotel_v3=partytest'})
        try:
            with urlopen(req) as page:return page.read().decode()
        except HTTPError as err:
            with err:return err.read().decode()

    def test_admin_reopen_relock_rotate(self):
        self.link();self.admin_start()
        code,res=self.post(self.payload(True),test_guest.PDF)
        self.assertEqual(code,200,res)
        html=self.admin_request()
        self.assertTrue('admin-toolbar' in html)
        self.assertTrue('value="party_reopen"' in html,html[:120])
        self.assertNotIn('demo123456789012',html)
        for failure in ({'csrf':'bad'},{'hotel_id':'2'},{'id':'2'},{'party_version':'0'},{'invitation_id':'2'}):
            self.admin_request('party_reopen',**failure)
            self.assertEqual(self.sql('SELECT locked FROM party_forms'),[(1,)])
        self.admin_request('party_reopen')
        self.assertEqual(self.sql('SELECT locked FROM party_forms'),[(0,)])
        first=self.payload()
        self.assertEqual(self.post(first,test_guest.PDF)[0],200)
        self.admin_request('party_rotate')
        self.assertEqual(self.post(first,test_guest.PDF)[0],410)
        with self.assertRaises(HTTPError) as e:urlopen(self.url42)
        self.assertEqual(e.exception.code,410);e.exception.close()
        token=self.sql('SELECT token FROM invitations')[0][0]
        self.assertNotEqual(token,'demo123456789012')
        self.url42=self.url42.split('&r=')[0]+'&r='+token
        self.assertEqual(self.sql('SELECT action FROM admin_audit'),[('party_reopen',),('party_rotate',)])
        b=dict(self.payload(True),upload_count='0',**{'guests[0][address]':'Corrected'})
        self.assertEqual(self.post(dict(b,**{'guests[0][name]':'Another guest'}))[0],409)
        self.assertEqual(self.post(b),(200,res))
        self.assertEqual(self.sql('SELECT id,address FROM guests'),[(1,'Corrected')])
        self.assertEqual(self.sql('SELECT guest_id FROM files'),[(1,),(1,)])
        self.assertEqual(self.sql('SELECT locked FROM party_forms'),[(1,)])
        self.assertEqual(self.sql('SELECT revision FROM integration_changes ORDER BY revision'),[(1,),(2,)])
        self.assertEqual(self.sql('SELECT action FROM party_history ORDER BY version'),
            [('party_submit',),('party_reopen',),('party_save',),('party_rotate',),('party_submit',)])

    def test_backup_draft_resumes_at_new_origin_and_path(self):
        import shutil
        self.link();self.admin_start()
        self.assertTrue(self.post(self.payload(),test_guest.PDF)[1]['ok'])
        archive=self.php("require 'backup.php';echo make_backup();")
        moved=self.root/'moved'
        moved.mkdir()
        for src in self.root.glob('*.php'):
            shutil.copy(src,moved)
        shutil.copytree(self.root/'assets',moved/'assets')
        code=("require 'app.php';require 'backup.php';"
              "query(\"INSERT INTO admins VALUES(1,'setup','temporary')\");"
              "backup_restore_path("+json.dumps(archive)+");")
        subprocess.run(['php','-d','session.save_path=.', '-r',code],cwd=moved,check=True)
        self.url=self.url.replace('127.0.0.1','localhost')+'moved/'
        self.url42=self.url+'index.php?lang=en&r=demo123456789012'
        form=self.payload(True)
        self.assertEqual(form['party_version'],'1')
        self.assertTrue(self.post(dict(form,upload_count='0'))[1]['ok'])
        self.assertEqual(self.sql('SELECT locked FROM party_forms'),[(0,)])
        with test_guest.sqlite3.connect(moved/'private/hotel.sqlite') as db:
            self.assertEqual(db.execute('SELECT locked FROM party_forms').fetchone(),(1,))
            self.assertEqual(db.execute('SELECT count(*) FROM files').fetchone(),(1,))
            self.assertEqual(db.execute('SELECT count(*) FROM party_history').fetchone(),(2,))
        db.close()

    def test_backup_of_pending_and_promoted_documents(self):
        import zipfile
        self.link();self.admin_start()
        self.assertTrue(self.post(self.payload(),test_guest.PDF)[1]['ok'])
        for locked in (0,1):
            backup="require 'backup.php';require 'auto_backup.php';"
            path=self.php(backup+'try{echo make_backup();}catch(Throwable $e){echo "blocked";}')
            self.assertNotEqual(path,'blocked')
            with zipfile.ZipFile(path) as z:
                pdfs=[n for n in z.namelist() if n.endswith('.pdf')]
                self.assertEqual(len(pdfs),1)
                self.assertEqual(z.read(pdfs[0]),test_guest.PDF)
                self.assertIn(b'demo123456789012',z.read('hotel.sqlite'))
            self.db.executescript("UPDATE party_forms SET version=1000;DELETE FROM party_history;")
            self.assertEqual(self.php(backup+'backup_restore_path('+json.dumps(path)+'); echo "ok";'),'ok')
            self.assertEqual(self.sql('SELECT locked,version FROM party_forms'),[(locked,locked+1)])
            self.assertEqual(self.sql('SELECT COUNT(*) FROM party_history'),[(locked+1,)])
            self.assertEqual(self.sql('PRAGMA foreign_key_check'),[])
            self.assertEqual(self.sql('SELECT count(*) FROM hostex_dirty'),[(0,)])
            with urlopen(self.url42,timeout=4) as restored:
                self.assertEqual(restored.status,200)
            self.assertEqual(self.sql('SELECT token FROM invitations'),[('demo123456789012',)])
            if not locked:
                self.assertTrue(self.post(dict(self.payload(True),upload_count='0'))[1]['ok'])
        self.assert_one()

    def test_administrator_change_invalidates_open_tab(self):
        self.link();self.admin_start()
        self.assertTrue(self.post(self.payload(True),test_guest.PDF)[1]['ok'])
        self.admin_request('party_reopen')
        old=dict(self.payload(True),upload_count='0')
        self.admin_request('edit',target_hotel=1,guest_count=1,arrival=old['arrival'],departure=old['departure'],
                           **{**{f'guests[1][{k}]': v for k,v in test_guest.PERSON.items()},'guests[1][name]':'Staff correction'})
        self.assertEqual(self.sql('SELECT name FROM guests'),[('Staff correction',)])
        self.assertEqual(self.post(old)[0],409)
        self.assertEqual(self.sql('SELECT name FROM guests'),[('Staff correction',)])
        with urlopen(self.url42) as page:self.assertIn('Staff correction',page.read().decode())

    def test_completeness_not_headcount(self):
        self.link();self.admin_start()
        self.assertTrue(self.post(self.payload(True),test_guest.PDF)[1]['ok'])
        def counts():
            return self.php("require 'integration.php';$b=rows('SELECT * FROM bookings')[0];echo invitation_progress(42),':',integration_invitation($b,true)['registered'];")
        self.assertEqual(counts(),'1:1')
        self.db.executescript('UPDATE bookings SET guest_count=2;')
        self.assertEqual(counts(),'1:1')
        self.db.executescript("UPDATE guests SET name='';")
        self.assertEqual(counts(),'0:0')
        self.db.executescript("UPDATE guests SET name='Corrected';DELETE FROM files;")
        self.assertEqual(counts(),'0:0')
        self.db.executescript("UPDATE guests SET passport_mode='domestic',age=0;")
        self.assertEqual(counts(),'1:1')
        self.db.executescript("UPDATE bookings SET deleted_at='now';")
        self.assertEqual(counts(),'0:0')
    def test_fixed_default_room(self):
        self.db.executescript("INSERT INTO settings VALUES('default_room_1','Demo suite');")
        self.assertTrue(self.post(self.data,test_guest.PDF)[1]['ok'])
        self.assertEqual(self.sql('SELECT room FROM bookings'),[('Demo suite',)])

    def test_reopened_draft_survives_staff_edit(self):
        self.link();self.admin_start()
        self.assertEqual(self.post(self.payload(True),test_guest.PDF)[0],200)
        self.admin_request('party_reopen')
        a=dict(self.payload(),upload_count='0',remarks='Pending guest note',guest_count='2',**{'guests[1][name]':'New child'})
        self.assertEqual(self.post(a)[0],200)
        self.admin_request('edit',target_hotel=1,guest_count=1,arrival=a['arrival'],departure=a['departure'],room='Suite',
                           **{f'guests[1][{k}]': v for k,v in test_guest.PERSON.items()})
        self.assertEqual(self.sql('SELECT room FROM bookings'),[('Suite',)])
        with urlopen(self.url42) as page: html=page.read().decode()
        self.assertTrue('Pending guest note' in html and 'New child' in html)

    def test_later_order_growth_needs_review(self):
        self.link()
        self.assertEqual(self.post(self.payload(True),test_guest.PDF)[0],200)
        self.assertEqual(self.php('echo party_progress_total(42,2);'),'1')
        self.db.executescript('UPDATE invitations SET guest_count=3,revision=revision+1;')
        self.assertEqual(self.php('echo party_progress_total(42,3);'),'3')
        self.assertEqual(self.sql('SELECT locked,submitted_total FROM party_forms'),[(1,1)])
