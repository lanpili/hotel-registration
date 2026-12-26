"""Admin scenarios with an ephemeral site and synthetic stays only."""
import json
import pathlib
import re
import shutil
import sqlite3
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class Desk(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.site = pathlib.Path(tmp.name)
        for p in ROOT.glob('*.php'):
            shutil.copy(p, self.site)
        shutil.copytree(ROOT / 'assets', self.site / 'assets')
        self.php("""require 'app.php';
          $db->exec("INSERT INTO admins VALUES(1,'Test operator','example');
          INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('Demo','one','one',''),('Other','two','two','');");
          $_SESSION=['admin_id'=>1,'auth_stamp'=>'example','csrf'=>'demo','admin_hotel_id'=>1];""")
        self.db = sqlite3.connect(self.site / 'private/hotel.sqlite')
        self.addCleanup(self.db.close)

    def php(self, code):
        p = subprocess.run(['php','-d','session.save_path='+str(self.site),'-r',
                            "session_id('desk');"+code], cwd=self.site, capture_output=True)
        self.assertEqual(p.returncode,0,p.stderr)
        self.assertEqual(p.stderr.replace(b'Hotel admin: RuntimeException\n', b'') if getattr(self, 'allow_rejection', False) else p.stderr, b'')
        return p.stdout.decode()

    def get(self, q='', post=None):
        method='POST' if post else 'GET'
        return self.php("$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='"+method+"';"
                        "parse_str('"+q+"',$_GET);$_POST=json_decode('"+json.dumps(post or {})+"',true);require 'admin.php';")

    def test_schema(self):
        self.assertEqual(self.db.execute("SELECT value FROM app_meta WHERE key='schema_version'").fetchone(), ('4',))
        self.assertIn('submission_hash', [c[1] for c in self.db.execute('pragma table_info(bookings)')])
        self.assertEqual(self.db.execute('select count(*) from admin_audit').fetchone(), (0,))

    def stays(self):
        for i,(name,cin,cout) in enumerate([('Leaving','09','11'),('Staying','10','12'),('Arriving','11','13')],1):
            self.db.execute("insert into bookings(id,reference,hotel_id,arrival,departure,guest_count,created_at) values (?,?,1,?,?,1,'')",
                            (i, 'Demo'+str(i),'2025-01-'+cin+'T16:00','2025-01-'+cout+'T11:00'))
            self.db.execute("insert into guests(booking_id,name,nationality,address,contact) values (?,?,'Japan','Test','Test')", (i,name))
        self.db.commit()

    def test_dates(self):
        self.stays()
        for mode,expected in [('arrival',[3]), ('departure',[1]), ('stay',[2,3]), ('related',[1,2,3])]:
            q='view=records&date=2025-01-11&sort=arrival&mode='+mode
            html=self.get(q)
            self.assertEqual(re.findall('class="reference">Demo([0-9])',html), list(map(str,expected)))
            csv=self.get(q+'&export=1')
            self.assertEqual(re.findall('Demo([0-9])',csv), list(map(str,expected)))
        self.assertEqual(self.get('view=records&date=2025-01-09&end=2025-01-10').count('class="card record"'),2)
        self.assertNotIn('Demo1',self.get('view=records&date=2025-02-30'))

    def test_corrected_dates(self):
        self.stays()
        self.db.execute("update bookings set actual_arrival='2025-02-02T17:00',actual_departure='2025-02-04T10:30' where id=1")
        self.db.commit()
        self.assertNotIn('Demo1',self.get('view=records&date=2025-01-09'))
        self.assertIn('2025-02-02 17:00',self.get('view=records&date=2025-02-02'))
        self.assertIn('2025-02-04T10:30',self.get('view=records&mode=stay&date=2025-02-03&export=1'))
        edit=self.get('view=edit&id=1&hotel_id=1')
        self.assertNotIn('name="actual_',edit)
        self.assertIn('value="2025-02-02T17:00"',edit)
        self.get('view=records',dict(action='edit',csrf='demo',hotel_id='1',id='1',guest_count='1',
            arrival='2025-02-06T16:00',departure='2025-02-07T11:00',guests={'1':{'name':'Leaving'}}))
        self.assertIn('Demo1',self.get('view=records&date=2025-02-06'))
        self.assertEqual(self.db.execute('select actual_arrival,actual_departure from bookings where id=1').fetchone(),('', ''))
        html=self.php("$_SERVER['REQUEST_METHOD']='GET';parse_str('start=2025-02-01&end=2025-02-28&hotel_id=1',$_GET);require 'roster_export.php';")
        self.assertIn('2025-02-06 16:00',html)
        for label in ('予定','実到着','実出発','Demo2'):
            self.assertNotIn(label,html)

    def linked(self):
        self.stays()
        self.db.executescript("""
            insert into invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
            values(1,1,'demo','ORDER<&','SecretToken00001','2025-01-09','2025-01-11',2,2000000000),
                  (2,2,'demo','OTHER','SecretToken00002','2025-01-09','2025-01-11',2,2000000000);
            update bookings set invitation_id=1 where id in (1,2);
        """)

    def test_invitation_progress_and_privacy(self):
        self.linked()
        page=self.get('view=records')
        self.assertEqual(page.count('2/2'),2)
        self.assertEqual(page.count('ORDER&lt;&amp;'),2)
        self.assertNotIn('SecretToken',page)
        self.assertNotIn('ORDER',self.get('view=records&export=1'))
        self.assertNotIn('ORDER',self.get('view=records&hotel_id=2'))

    def test_invitation_capacity_and_hotel_guards(self):
        self.linked()
        self.allow_rejection=True
        def act(action,id=1,**params):
            self.get('view=records',dict(action=action,id=str(id),csrf='demo',hotel_id='1',**params))
        def edit(target='1'):
            act('edit',target_hotel=target,guest_count='2',arrival='2025-01-09T16:00',
                departure='2025-01-11T11:00',guests={'1':{'name':'Leaving'}})
        def state():
            return self.db.execute('select hotel_id,guest_count,deleted_at is null from bookings order by id').fetchall()[:2]
        edit()
        self.assertEqual(state()[0],(1,1,1))
        act('delete',2)
        edit('2')
        self.assertEqual(state()[0],(1,1,1))
        edit()
        act('add_roster_guest')
        self.assertEqual(self.db.execute('select count(*) from guests where booking_id=1').fetchone(),(2,))
        act('restore',2)
        self.assertEqual(state(),[(1,2,1),(1,1,0)])
        act('delete')
        act('restore',2)
        self.assertEqual(state()[1],(1,1,1))
        act('delete_hotel',2)
        self.assertEqual(self.db.execute('select count(*) from hotels').fetchone(),(2,))

    def test_audit(self):
        self.stays()
        self.get('view=records&export=1&hotel_id=1&q=PRIVATE')
        self.get('view=records&hotel_id=1',dict(action='delete',csrf='demo',id='2',hotel_id='1'))
        self.assertEqual(self.db.execute('select operator, action, hotel_id,subject from admin_audit order by id').fetchall(),
                         [('Test operator','records_csv',1,None),('Test operator','delete',1,2)])
        history=self.get('view=audit')
        self.assertIn('Test operator', history)
        self.assertNotIn('PRIVATE',history)
        self.assertNotIn('Staying',history)
        self.assertNotIn('Test operator', self.php("$_SESSION=[];session_id('outsider');$_SERVER['REQUEST_METHOD']='GET';$_GET=['view'=>'audit'];require 'admin.php';"))

    def test_retired_report_and_excel_return_records(self):
        self.stays()
        self.db.execute("""INSERT INTO admin_audit(occurred_at,admin_id,operator,action,hotel_id,outcome)
                           VALUES('2025-01-01',1,'Former operator','monthly_xlsx',1,'ok')""")
        self.db.commit()
        for suffix in ('','&xlsx=1&scope=one','&xlsx=1&scope=all'):
            with self.subTest(suffix=suffix):
                page=self.get('view=monthly&hotel_id=1&month=2025-02'+suffix)
                self.assertTrue('data-panel="records"' in page and 'Demo1' in page)
                for retired in ('view=monthly','data-panel="monthly"','xlsx=1'):
                    self.assertFalse(retired in page,retired)
        self.assertEqual(self.db.execute("SELECT operator FROM admin_audit WHERE action='monthly_xlsx'").fetchall(),[('Former operator',)])
        self.assertIn('Former operator',self.get('view=audit'))

    def test_records_landing(self):
        self.stays()
        self.db.execute("update bookings set arrival=date('now','+9 hours')||'T16:00',departure=date('now','+9 hours','+1 day')||'T11:00'")
        self.db.execute("update guests set name='Same' where booking_id<>2")
        self.db.commit()
        home=self.get()
        self.assertEqual(home.count('class="card record"'),3)
        self.assertIn('Same',home)
        for query in ('', 'view=home', 'view=orders'):
            page=self.get(query)
            self.assertEqual(page.count('class="card record"'),3)
            for retired in ['desk-home','data-kpi=','data-panel="orders"','orders_file','view=orders&amp;hotel_id']:
                self.assertFalse(retired in page,retired)
        self.assertEqual(self.get('view=records&flag=duplicate').count('class="card record"'),2)
        self.assertEqual(self.get('view=records&flag=missing').count('class="card record"'),3)
        self.assertNotIn('desk-home',self.get('view=records'))

    def test_delivery(self):
        for i in range(24):
            self.db.execute("""INSERT INTO integration_outbox(event_id,event_type,booking_id,revision,payload,created_at,available_at,attempts,delivered_at)
              VALUES (?,'registration.created',1,1,'PRIVATE',strftime('%Y-%m-%dT%H:%M:%S+09:00','now','+9 hours'),'2030-01-01T01:02:03+09:00',?,?)""", (str(i), 6 if i==0 else 1,None if i<22 else '2020-01-01T00:00:00+09:00'))
        self.db.commit()
        p=self.get('view=integration&queue_page=2')
        self.assertTrue('data-delivery="exhausted"' in p and '2030-01-01 01:02' in p)
        self.assertNotIn('PRIVATE',p)
        self.assertIn('8.3%',p)
        self.assertEqual(self.get('view=integration&queue_state=sent').count('data-delivery="sent"'),2)
        self.assertIn('queue-alert',self.get())
        self.get('view=integration',dict(action='integration_retention',csrf='demo',retention='30'))
        self.php("require 'app.php';desk_trim_delivered();")
        self.assertEqual(self.db.execute('select count(*),count(delivered_at) from integration_outbox').fetchone(),(22,0))

    def test_languages(self):
        for code,heading,guest in [('ko','숙박 등록','동행인'),('zh-TW','入住登記','同行者')]:
            text=self.php("$_SERVER['SCRIPT_NAME']='index.php';$_GET=['lang'=>'"+code+"','hotel'=>'one'];require 'index.php';")
            self.assertIn(heading,text[:1200])
            self.assertIn(guest,text)
            self.assertIn('lang="'+code+'"',text[:200])
            self.assertIn('lang="zh-CN"',self.php("$_SERVER['SCRIPT_NAME']='admin.php';$_SERVER['REQUEST_METHOD']='GET';require 'admin.php';")[:200])

    def test_receipt_languages(self):
        for code,receipt,progress in [('ko','등록 확인서 저장','입력 완료'),('zh-TW','儲存登記回條','已填妥')]:
            html=self.php("$_SERVER['SCRIPT_NAME']='index.php';$_GET=['lang'=>'"+code+"','hotel'=>'one'];require 'index.php';")
            self.assertTrue(receipt in html and progress in html,code)
            self.assertNotIn('Please check the details below',html[-4500:])

    def test_admin_language_menu(self):
        for code in ['zh','ja','en']:
            page=self.get('view=records&hotel_id=2&lang='+code)
            menu=page.split('<nav class="languages">',1)[1].split('</nav>',1)[0]
            self.assertEqual(set(re.findall(r'lang=([\w-]+)',menu)),{'zh','ja','en'})
            self.assertIn('hotel_id=2',menu)

    def test_menu(self):
        page=self.get()
        for link in ['view=records','view=hotels','view=settings','roster_export.php','assets/desk.css']:
            self.assertTrue(link in page,link)
        self.assertIn('한국',self.php("$_SERVER['SCRIPT_NAME']='index.php';$_GET=['hotel'=>'one','lang'=>'ko'];require 'app.php';echo nationality_label('South Korea');"))
        self.assertEqual(self.php("require 'app.php';echo normalize_nationality('日本國').'/'.normalize_nationality('일본');"),'Japan/Japan')

    def test_protected_views(self):
        for view in ['settings','orders','monthly','audit','backup','integration','home']:
            html=self.php("session_id('noauth');$_SERVER['REQUEST_METHOD']='GET';$_GET=['view'=>'"+view+"','xlsx'=>1];require 'admin.php';")
            self.assertIn('card login',html[:1300]);self.assertNotIn('desk-home',html)
        for v in ['settings','backup']:
            html=self.get('view='+v+'&hotel_id=2')
            self.assertTrue('data-panel="'+v+'"' in html,v)

    def test_navigation_density(self):
        records=self.get('view=records')
        nav=records.split('toolbar admin-toolbar',1)[1].split('</nav>')[0]
        self.assertEqual(re.findall(r'href="([^"&]+)',nav),[
            'admin.php?view=records','roster_export.php?hotel_id=1','admin.php?view=hotels','admin.php?view=settings'])
        for k in ['view=home','view=orders','view=integration','view=audit','view=backup']:
            self.assertFalse(k in nav,k)
        self.assertIn('view=deleted&amp;hotel_id=1',records)
        self.assertIn('name="hotel_id"',records)
        self.assertIn('name="date"',records)
        self.assertIn('name="q"',records)
        self.assertIn('name="flag"',records)
        settings=self.get('view=settings')
        self.assertTrue('备份与恢复' in settings)
        for k in ['view=backup','view=integration','view=update','view=password','view=audit','value="logout"','value="save_system_name"']:
            self.assertTrue(k in settings,k)
        self.assertIn('view=records&amp;hotel_id=1',records)
        self.assertTrue('view=edit&amp;hotel_id=1&amp;id=1' in self.get_after_seed())

    def get_after_seed(self):
        self.stays()
        return self.get('view=records')
    def test_empty_install_starts_at_hotels(self):
        self.db.execute('delete from hotels')
        self.db.commit()
        page=self.get()
        self.assertTrue('value="add_hotel"' in page)
        self.assertTrue('view=settings' in page)
        self.assertFalse('view=monthly' in page)

    def test_retired_routes_cannot_modify_snapshots(self):
        self.db.execute("insert into settings values('integration_orders_1','legacy')")
        self.db.commit()
        snapshot=self.site/'private/orders/1-legacy.json'
        snapshot.parent.mkdir()
        snapshot.write_bytes(b'{"legacy":true}')
        for action in ('orders_import','orders_clear'):
            result=self.get('view=orders&hotel_id=1',dict(action=action,hotel_id=1,csrf='demo'))
            self.assertFalse('orders_file' in result)
        self.assertEqual(self.db.execute("select value from settings where key='integration_orders_1'").fetchone(),('legacy',))
        self.assertEqual(self.db.execute('select count(*) from admin_audit').fetchone(),(0,))
        result=subprocess.run(['php','orders_import.php','1','-'],cwd=self.site,input=b'{}',capture_output=True)
        self.assertNotEqual(result.returncode,0)
        self.assertIn(b'retired',result.stderr)
        self.assertEqual(snapshot.read_bytes(),b'{"legacy":true}')