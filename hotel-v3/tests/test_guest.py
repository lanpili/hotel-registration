"""Guest regression tests. Only synthetic data, loopback and temporary copies."""
import json
import os
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import urlopen, Request

ROOT = Path(__file__).resolve().parents[1]
PDF = b'%PDF-1.4\nFake A\n%%EOF'
PERSON = dict(name='Demo One', age='20', nationality='France', passport_mode='copy',
              contact='Demo Phone', address='Demo Address', previous_place='A', next_place='B', sex='other')


class Site(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        for src in ROOT.glob('*.php'):
            shutil.copy(src, self.root)
        shutil.copytree(ROOT / 'assets', self.root / 'assets')
        php = ['php', '-d', 'session.save_path=' + tmp.name]
        subprocess.run(php + ['-r', "require 'app.php';"], cwd=tmp.name, check=True)
        self.db = sqlite3.connect(self.root / 'private/hotel.sqlite')
        self.addCleanup(self.db.close)
        self.db.executescript("""
            INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('Test','one','one',''),('Other','two','two','');
            INSERT INTO settings VALUES('integration_webhook','1');
        """)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            address = '127.0.0.1:%d' % sock.getsockname()[1]
        self.url = 'http://' + address + '/'
        self.page_url = self.url + 'index.php?hotel=one&lang=en'
        server = subprocess.Popen(php + ['-S', address], cwd=tmp.name, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, 4)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                with urlopen(self.page_url, timeout=2) as page:
                    self.token = dict(re.findall(r'name="(reference|form_issued_at|form_signature)" value="([a-fA-F0-9]+)"', page.read().decode()))
                break
            except OSError:
                time.sleep(.02)
        self.assertEqual(len(self.token), 3)
        self.token.update(hotel='one', lang='en')
        self.data = dict(self.token, guest_count='1', arrival='2027-01-09T10:00', departure='2027-01-11T10:00',
                         upload_count='1', **{f'guests[0][{k}]': v for k,v in PERSON.items()})

    def post(self, data, pdf=None):
        body = b''.join(f'--GuestTest\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k,v in data.items())
        if pdf:
            body += b'--GuestTest\r\nContent-Disposition: form-data; name="documents[0][]"; filename="demo.pdf"\r\nContent-Type: application/pdf\r\n\r\n' + pdf + b'\r\n'
        req = Request(self.url+'submit.php', body+b'--GuestTest--\r\n', {'Content-Type':'multipart/form-data; boundary=GuestTest'})
        try:
            response = urlopen(req, timeout=5)
        except HTTPError as error:
            response = error
        with response:
            return response.status, json.load(response)

    def assert_one(self):
        for table in ['bookings','guests','files','integration_changes']:
            self.assertEqual(self.db.execute('SELECT COUNT(*) FROM '+table).fetchone()[0], 1, table)
        self.assertEqual([f.read_bytes() for f in self.root.glob('private/files/*/*.pdf')], [PDF])


class Requests(Site):
    def test_browser_preference(self):
        cases=[('ja-JP','ja'),('ko-KR','ko'),('en-GB','en'),('zh','zh-CN'),('zh-HK','zh-TW'),
               ('ZH_mo','zh-TW'),('zh-TW','zh-TW'),('zh-Hant-US','zh-TW'),('zh-Hans-HK','zh-CN'),
               ('zh-SG','zh-CN'),('zh-CN','zh-CN'),('de, fr','en'),('','en'),('fr,ko;q=0.8,en;q=0.7','ko'),
               ('ja;q=0,zh-Hant;q=0.2,ko;q=0.7','ko'),('zh;q=0.5,ja;q=0.5','zh-CN'),('ja;q=bogus,fr','en')]
        for header,expected in cases:
            with self.subTest(header=header):
                with urlopen(Request(self.url+'index.php?hotel=one',headers={'Accept-Language':header}),timeout=4) as page:
                    doc=page.read().decode()
                    self.assertEqual(re.search('<html lang="([^"]+)"',doc)[1],expected)
                    self.assertIn('name="lang" value="'+('zh' if expected=='zh-CN' else expected)+'"',doc)

    def test_link_beats_auto_not_sticky(self):
        from http.cookiejar import CookieJar
        from urllib.request import build_opener, HTTPCookieProcessor
        op=build_opener(HTTPCookieProcessor(CookieJar()))
        for param,expect in [('&lang=zh-HK','zh-TW'),('&lang=en','en'),('&lang=bad','ja'),('','ja')]:
            req=Request(self.url+'index.php?hotel=one'+param,headers={'Accept-Language':'ja-JP'})
            with op.open(req) as response:
                self.assertIn('lang="'+expect+'"',response.read().decode()[:150])
    def test_extra_languages_use_guest_locale_and_fallback(self):
        result = subprocess.check_output(['php','-r', """
            function guest_locale(string $zh): ?string {return $zh==='已填完' ? 'Demo' : null;}
            require 'guest_messages.php';
            foreach(['zh-TW','ko'] as $lang){$m=guest_messages();echo $m['complete'].'|'.$m['incomplete'].";";}
        """], cwd=self.root, text=True)
        self.assertEqual(result, 'Demo|Incomplete;Demo|Incomplete;')

    def test_retry_compares_saved_content_and_file_bytes(self):
        status, first = self.post(self.data, PDF)
        self.assertEqual(status, 200, first)
        self.assertEqual(self.post(dict(self.data, lang='ja'), PDF)[1]['reference'], first['reference'])
        for data, pdf in [(dict(self.data, departure='2027-01-12T10:00'), PDF),
                          (self.data, PDF.replace(b'Fake A', b'Fake B')),
                          (dict(self.data, **{'guests[0][name]':'Demo Two'}), PDF), (self.data, None)]:
            code, result = self.post(data, pdf)
            self.assertEqual(code, 409, result)
            self.assertFalse(result['ok'])
            self.assertEqual(result['code'], 'submission_conflict')
            self.assertIn('not saved', result['error'])
        self.assert_one()
        self.assertEqual(self.db.execute('SELECT departure FROM bookings').fetchone()[0], self.data['departure'])
    def test_status_is_signed_scoped_and_read_only(self):
        query = dict(self.token, action='status')
        self.assertEqual(self.post(query), (200, {'ok':True, 'received':False}))
        ref = self.post(self.data, PDF)[1]['reference']
        for invalid in [dict(query, hotel='two'), dict(query, form_signature=''), dict(query,form_issued_at='1')]:
            code, result = self.post(invalid)
            self.assertGreaterEqual(code, 400)
            self.assertNotIn('reference', result)
        self.assertEqual(self.post(query), (200, {'ok':True, 'received':True, 'reference':ref}))
        self.assertEqual(self.post(dict(self.data,action='status'), PDF)[0], 409)
        self.db.execute('UPDATE bookings SET submission_hash=NULL')
        self.db.commit()
        self.assertEqual(self.post(self.data,PDF)[0],409)
        self.db.execute('UPDATE bookings SET hotel_id=2')
        self.db.commit()
        code, result = self.post(query)
        self.assertEqual(code, 409)
        self.assertNotIn('reference',result)
        self.assert_one()
try:
    from playwright.sync_api import sync_playwright
except ImportError:
    sync_playwright = None


@unittest.skipUnless(sync_playwright, 'Install playwright and Chromium for browser tests')
class Browser(Site):
    def setUp(self):
        super().setUp()
        pw = sync_playwright().start()
        self.addCleanup(pw.stop)
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
        self.addCleanup(browser.close)
        p = self.p = browser.new_context(viewport={'width':390, 'height':844}).new_page()
        p.set_default_timeout(2500)
        self.errors = []
        p.on('pageerror', lambda e: self.errors.append(str(e)))
        self.dialogs = []
        self.confirm = True
        def answer(dialog):
            self.dialogs.append(dialog.message)
            dialog.accept() if self.confirm else dialog.dismiss()
        p.on('dialog', answer)
        p.goto(self.page_url)
        self.ready()

    def ready(self):
        self.p.wait_for_function('!document.getElementById("submitButton").disabled')
        self.assertEqual(self.errors, [])

    def attach(self):
        self.p.locator('.guest-card').first.locator('input[type=file]').set_input_files(
            dict(name='demo.pdf', mimeType='application/pdf', buffer=PDF))
        self.p.wait_for_selector('.file-preview')

    def draft(self):
        return self.p.evaluate('''async () => {
            const value = await readDraft();
            return value ? value.guests.map(guest => guest.files.length) : null;
        }''')

    def wait_draft(self, expected=True):
        for _ in range(60):
            if (self.draft() is not None) == expected:
                return
            self.p.wait_for_timeout(30)
        self.fail('Draft persistence did not change')

    def start(self):
        p = self.p
        p.fill('[name=remarks]', 'Draft Demo')
        p.select_option('[name=guest_count]', '2')
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        self.attach()
        self.wait_draft()

    def test_new_hotel_link_guest_submit_and_admin_login(self):
        import secrets
        p=self.p
        self.db.execute("INSERT INTO settings VALUES('default_hotel_id','1')")
        self.db.commit()
        password=secrets.token_hex(9)
        p.goto(self.url+'admin.php?lang=en')
        p.fill('[name=username]','Tester')
        p.fill('[name=password]',password)
        p.fill('[name=confirm]',password)
        p.locator('.login button').click()
        create=p.locator('form:has([value=add_hotel])')
        self.assertFalse(create.is_visible(), 'Add hotel must start collapsed')
        toggle=p.locator('details:has([value=add_hotel]) > summary')
        toggle.click()
        create.locator('[name=name]').fill('Third Hotel')
        toggle.click()
        self.assertFalse(create.is_visible())
        toggle.click()
        self.assertEqual(create.locator('[name=name]').input_value(),'Third Hotel')
        create.locator('[name=slug]').fill('third-hotel')
        create.locator('button[type=submit]').click()
        self.assertFalse(create.is_visible())
        links=p.locator('[data-copy-link]').evaluate_all('els=>els.map(e=>e.dataset.copyLink)')
        self.assertTrue(any(v.endswith('/index.php') for v in links),links)
        link=next(v for v in links if v.endswith('/index.php?hotel=third-hotel'))
        p.set_extra_http_headers({'Accept-Language':'ko-KR'})
        p.goto(self.url+link.lstrip('/') if link.startswith('/') else link)
        self.ready()
        self.assertEqual(p.input_value('[name=hotel]'),'third-hotel')
        self.assertEqual(p.input_value('[name=lang]'),'ko')
        self.fill_valid()
        with p.expect_response('**/submit.php') as response:
            p.click('#submitButton')
        self.assertEqual(response.value.headers['content-language'],'ko')
        p.wait_for_selector('#success')
        ref=p.inner_text('#successReference')
        self.assert_one()
        self.assertEqual(self.db.execute('select hotel_id from bookings').fetchone(),(3,))
        self.assertEqual(self.db.execute("select value from settings where key='default_hotel_id'").fetchone(),('1',))
        self.assertTrue(list(self.root.glob('private/files/third-hotel/*.pdf')))
        p.goto(self.url+'admin.php?view=settings')
        self.assertEqual(p.locator('html').get_attribute('lang'),'en')
        p.locator('.settings-logout button').click()
        p.fill('[name=username]','Tester')
        p.fill('[name=password]',password)
        p.locator('.login button').click()
        p.wait_for_selector('[data-panel=records]')
        p.select_option('.record-tools select[name=hotel_id]','3')
        p.wait_for_selector('.record')
        self.assertIn(ref,p.inner_text('.record'))
        p.select_option('.record-tools select[name=hotel_id]','1')
        p.wait_for_selector('.record',state='detached')
        self.assertNotIn(ref,p.inner_text('body'))
        self.assertEqual(self.errors,[])

    def hotel_admin(self):
        self.db.executescript("""
          INSERT INTO settings VALUES('default_hotel_id','1'),('default_room_1','101');
          UPDATE hotels SET address='East & West',phone='03-1234',map_url='https://maps.app.goo.gl/demo',
            map_embed='https://www.google.com/maps/embed?pb=test' WHERE id=1;
          UPDATE hotels SET active=0 WHERE id=2;
        """)
        self.admin_session()
        self.p.goto(self.url+'admin.php?view=hotels&lang=zh')

    def test_copy_hotel_as_new_draft(self):
        self.hotel_admin()
        p=self.p
        before=self.db.execute('SELECT * FROM hotels ORDER BY id').fetchall()
        for lang,label in [('ja','コピーして追加'),('en','Duplicate'),('zh','复制添加')]:
            p.goto(self.url+'admin.php?view=hotels&lang='+lang)
            p.click('#hotel-1 summary')
            p.fill('#hotel-1 [name=phone]','not saved')
            button=p.locator('#hotel-1 [data-copy-hotel]')
            self.assertEqual(button.count(),1)
            self.assertEqual(button.inner_text(),label)
            button.click()
            form=p.locator('#hotel-add form')
            self.assertTrue(form.is_visible())
            self.assertEqual(p.evaluate('document.activeElement.name'),'name')
            self.assertIn('Test',form.inner_text())
            for field in ('name','slug','default_room'):
                self.assertEqual(form.locator('[name='+field+']').input_value(),'')
            self.assertEqual(form.locator('[name=phone]').input_value(),'03-1234')
            self.assertLessEqual(p.evaluate('document.documentElement.scrollWidth'),390)
        form.locator('[name=name]').fill('East branch')
        self.confirm=False
        p.click('#hotel-2 summary')
        p.click('#hotel-2 [data-copy-hotel]')
        self.assertTrue(self.dialogs)
        self.assertEqual(form.locator('[name=name]').input_value(),'East branch')
        self.assertEqual(self.db.execute('SELECT * FROM hotels ORDER BY id').fetchall(),before)
        self.confirm=True
        form.locator('[name=slug]').fill('east')
        form.locator('[type=submit]').click()
        self.assertEqual(self.db.execute('SELECT * FROM hotels WHERE id<3 ORDER BY id').fetchall(),before)
        self.assertEqual(self.db.execute('SELECT name,slug,folder_key,address,phone,map_url,map_embed FROM hotels WHERE id=3').fetchone(),
            ('East branch','east','east','East & West','03-1234','https://maps.app.goo.gl/demo','https://www.google.com/maps/embed?pb=test'))
        self.assertEqual(self.db.execute("SELECT value FROM settings WHERE key='default_room_3'").fetchone(),('',))
        self.assertEqual(p.locator('.hotel-fold[open]').count(),0)
        self.assertEqual(self.errors,[])

    def test_add_hotel_validation_and_retry(self):
        self.hotel_admin()
        p=self.p
        p.click('#hotel-add summary')
        form=p.locator('#hotel-add form')
        slug=form.locator('[name=slug]')
        self.assertFalse(form.evaluate('f=>f.checkValidity()'))
        form.locator('[name=name]').fill('A & B')
        form.locator('[name=default_room]').fill('102')
        for invalid in ('two','one','bad--slug','Capital'):
            slug.fill(invalid)
            self.assertFalse(slug.evaluate('e=>e.checkValidity()'))
        slug.fill('new-hotel')
        self.assertTrue(slug.evaluate('e=>e.checkValidity()'))
        self.assertEqual(form.locator('output').inner_text(),self.url+'index.php?hotel=new-hotel')
        # A concurrent add after page load must be caught at save time.
        self.db.execute("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('New','new-hotel','new-hotel','')")
        self.db.commit()
        submit=form.locator('[type=submit]')
        submit.click()
        self.assertTrue(form.is_visible())
        self.assertIn('已被使用',p.inner_text('.notice.error'))
        self.assertEqual(form.locator('[name=name]').input_value(),'A & B')
        self.assertEqual(form.locator('[name=default_room]').input_value(),'102')
        slug.fill('new-hotel-2')
        form.locator('[name=map_url]').fill('https://example.org/invalid')
        submit.click()
        self.assertTrue(form.is_visible())
        self.assertEqual(slug.input_value(),'new-hotel-2')
        p.click('#clear-hotel')
        self.assertEqual(slug.input_value(),'')
        self.assertEqual(form.locator('[name=default_room]').input_value(),'')
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM hotels').fetchone(),(3,))
        self.assertEqual(self.errors,[])

    def test_hotel_folds(self):
        self.hotel_admin()
        p=self.p
        for width in (320,390,1024):
            p.set_viewport_size({'width':width,'height':844})
            for lang in ('zh','en','ja'):
                p.goto(self.url+'admin.php?view=hotels&lang='+lang)
                cards=p.locator('.hotel-card')
                self.assertEqual(cards.count(),2)
                for i,hotel in enumerate(('Test','Other')):
                    card=cards.nth(i)
                    self.assertFalse(card.locator('[name=name]').is_visible())
                    summary=card.locator('summary')
                    self.assertIn(hotel,summary.inner_text())
                    self.assertIn('0',summary.inner_text())
                    self.assertTrue(summary.locator('.active' if not i else '.inactive').is_visible())
                    summary.click()
                    self.assertTrue(card.locator('[name=name]').is_visible())
                    self.assertTrue(card.evaluate('''el=>el.querySelector('form.inline').getBoundingClientRect().top >
                        el.querySelector('[name=map_embed]').getBoundingClientRect().bottom'''))
                    self.assertFalse(cards.nth(1-i).locator('[name=name]').is_visible())
                    self.assertLessEqual(p.evaluate('document.documentElement.scrollWidth'),width)
                    summary.click()
        self.assertEqual(self.errors,[])

    def admin_session(self):
        self.db.execute("insert into admins values (1,'Demo','example')")
        self.db.commit()
        subprocess.run(['php','-d','session.save_path='+str(self.root),'-r',
          "session_id('demoadmin');require 'app.php';$_SESSION=['admin_id'=>1,'auth_stamp'=>'example','admin_hotel_id'=>2];"],cwd=self.root,check=True)
        p=self.p
        p.context.add_cookies([dict(name='hotel_v3',value='demoadmin',url=self.url)])

    def test_mobile_admin_four_tabs_and_settings(self):
        self.admin_session()
        p=self.p
        for width in (320,390,1024):
            p.set_viewport_size({'width':width,'height':844})
            for code in ('ja','zh','en'):
                p.goto(self.url+'admin.php?lang='+code)
                nav=p.locator('.admin-toolbar a')
                self.assertEqual(nav.count(),4)
                self.assertEqual(p.input_value('[name=hotel_id]'),'2')
                self.assertEqual(len(set(nav.evaluate_all('els=>els.map(e=>e.offsetTop)'))),1)
                self.assertLessEqual(p.evaluate('document.documentElement.scrollWidth'),width)
                self.assertTrue(p.locator('[name=q]').is_visible())
                self.assertFalse(p.locator('[name=flag]').is_visible())
        p.locator('.filter-more summary').click()
        self.assertTrue(p.locator('[name=flag]').is_visible())
        p.locator('.admin-toolbar a').last.click()
        p.wait_for_selector('[data-panel=settings]')
        self.assertEqual(p.locator('.settings-list a').count(),5)
        p.locator('.settings-list a[href*="view=audit"]').click()
        p.wait_for_selector('a[href*="view=settings"]')
        self.assertEqual(self.errors,[])

    def test_mobile_local_actions(self):
        p = self.p
        p.set_viewport_size({'width':320, 'height':720})
        p.fill('[name=remarks]', 'Draft')
        for selector in ('#saveLocal', '#submitButton'):
            self.assertTrue(p.evaluate("""s=>{
                const b=document.querySelector(s), r=b?.getBoundingClientRect();
                return !!r && r.bottom<=innerHeight && r.height>=44 &&
                    b.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
            }""", selector))
        p.click('#saveLocal')
        self.wait_draft()
        self.assertEqual(p.evaluate('(async()=> (await readDraft()).booking.remarks)()'), 'Draft')

    def test_local_leave_guard_only_until_durable_save(self):
        p = self.p
        guard = "!window.dispatchEvent(new Event('beforeunload',{cancelable:true}))"
        p.fill('[name=remarks]', 'Synthetic')
        self.assertTrue(p.evaluate(guard))
        self.wait_draft()
        self.assertFalse(p.evaluate(guard))
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        self.attach()
        p.evaluate('saveDraft()')
        self.assertTrue(p.evaluate(guard))
        p.check('#saveFiles')
        p.wait_for_function('async()=> (await readDraft()).guests[0].files.length===1')
        self.assertFalse(p.evaluate(guard))

    def test_switch_language_warns_before_losing_unsaved_files(self):
        self.fill_valid()
        self.confirm=False
        self.p.locator('.languages a',has_text='日本語').click()
        self.assertTrue(self.dialogs)
        self.assertEqual(self.p.locator('.file-preview').count(),1)
        self.assertEqual(self.p.input_value('[name=lang]'),'en')

    def test_language_switch_remembers_only_manual_choice(self):
        p=self.p
        p.set_extra_http_headers({'Accept-Language':'ja-JP'})
        p.goto(self.url+'index.php?hotel=two')
        self.ready()
        self.assertEqual(p.locator('html').get_attribute('lang'),'ja')
        p.fill('[name=remarks]','Example text')
        with p.expect_navigation():
            p.locator('.languages a',has_text='繁中').click()
        self.ready()
        self.assertEqual(p.input_value('[name=remarks]'),'Example text')
        self.assertEqual(p.input_value('[name=hotel]'),'two')
        self.assertEqual(p.locator('html').get_attribute('lang'),'zh-TW')
        p.context.clear_cookies(name='hotel_v3')
        p.goto(self.page_url)
        self.ready()
        self.assertEqual(p.locator('html').get_attribute('lang'),'zh-TW')
        self.assertEqual(p.input_value('[name=remarks]'),'')
        with p.expect_navigation():
            p.locator('.languages a',has_text='한국어').click()
        self.ready()
        self.assertEqual(p.input_value('[name=lang]'),'ko')
        p.goto(self.url+'admin.php')
        self.assertEqual(p.locator('html').get_attribute('lang'),'zh-CN')
        p.goto(self.page_url)
        self.ready()
        self.assertEqual(p.input_value('[name=lang]'),'ko')
        self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone(),(0,))

    def test_paused_hotel_language_switch_updates_saved_preference(self):
        p = self.p
        self.db.execute("UPDATE hotels SET active=0 WHERE slug='two'")
        self.db.commit()
        p.context.add_cookies([dict(name='hotel_guest_lang', value='zh-TW', url=self.url)])
        paused = self.url + 'index.php?hotel=two&lang=en'
        self.assertEqual(p.goto(paused).status, 410)
        self.assertEqual(p.locator('html').get_attribute('lang'), 'zh-TW')
        with p.expect_navigation() as navigation:
            p.locator('.languages a', has_text='한국어').click()
        self.assertEqual(navigation.value.status, 410)
        self.assertEqual(p.evaluate("new URL(location.href).searchParams.get('hotel')"), 'two')
        self.assertEqual(p.locator('form').count(), 0)
        self.assertEqual([c['value'] for c in p.context.cookies() if c['name']=='hotel_guest_lang'], ['ko'])
        self.assertEqual(p.locator('html').get_attribute('lang'), 'ko')
        self.assertIn('등록이 중단', p.inner_text('.notice'))
        self.assertEqual(self.errors, [])

    def test_clear_resets_hidden_guests_and_pagehide_does_not_resave(self):
        p = self.p
        self.start()
        p.select_option('[name=guest_count]', '1')
        p.click('#clearDraft')
        self.wait_draft(False)
        p.evaluate("window.dispatchEvent(new PageTransitionEvent('pagehide'))")
        self.assertIsNone(self.draft())
        p.reload()
        self.ready()
        self.assertEqual(p.input_value('[name=remarks]'), '')
        self.assertEqual(p.locator('.file-preview').count(), 0)
        self.assertEqual(p.locator('.guest-card').count(), 1)
        self.assertIsNone(self.draft())
        p.fill('[name=remarks]', 'New draft')
        self.wait_draft()
    def test_documents_require_opt_in_and_reselection(self):
        p = self.p
        self.start()
        self.assertEqual(self.draft(), [0,0])
        p.reload()
        self.ready()
        self.assertEqual(p.locator('.file-preview').count(),0)
        self.assertIn('select', p.locator('.reselect').first.inner_text().lower())
        p.check('#saveFiles')
        self.attach()
        p.evaluate('saveDraft()')
        self.assertEqual(self.draft(), [1,0])
        p.goto(self.page_url.replace('lang=en','lang=ja'))
        self.ready()
        self.assertTrue(p.is_checked('#saveFiles'))
        self.assertEqual(p.locator('.file-preview').count(),1)
        p.uncheck('#saveFiles')
        self.assertEqual(self.draft(), [0,0])
        p.reload()
        self.ready()
        self.assertFalse(p.is_checked('#saveFiles'))
        self.assertEqual(p.locator('.file-preview').count(),0)
    def fill_valid(self):
        p = self.p
        p.fill('[name=arrival]', self.data['arrival'])
        p.fill('[name=departure]', self.data['departure'])
        p.select_option('[name=guest_count]', '1')
        for k,v in PERSON.items():
            target = p.locator(f'[name="guests[0][{k}]"]')
            if k in ('passport_mode','sex'):
                target.select_option(v)
            else:
                target.fill(v)
        self.attach()

    def interrupt(self, committed):
        p = self.p
        def drop(route):
            if committed:
                self.assertTrue(route.fetch().json()['ok'])
            route.abort()
        p.route('**/submit.php', drop, times=1)
        key = p.input_value('[name=reference]')
        p.click('#submitButton')
        p.wait_for_selector('#feedback')
        return key

    def test_blocked_indexeddb_keeps_only_request_in_tab(self):
        p=self.p
        p.add_init_script("Object.defineProperty(window,'indexedDB',{value:undefined})")
        p.reload()
        self.ready()
        self.assertTrue(p.is_disabled('#saveFiles'))
        self.fill_valid()
        key=self.interrupt(True)
        stored=p.evaluate('JSON.stringify(sessionStorage)')
        self.assertIn(key,stored)
        for text in ('Demo One','Demo Phone','demo.pdf'):
            self.assertNotIn(text,stored)
        p.reload()
        self.ready()
        p.wait_for_selector('#success')
        self.assertNotIn(key,p.evaluate('JSON.stringify(sessionStorage)'))
        self.assert_one()

    def test_lost_receipt_reload_checks_original_without_file(self):
        p = self.p
        self.fill_valid()
        key = self.interrupt(True)
        p.reload()
        self.ready()
        self.assertEqual(p.input_value('[name=reference]'),key)
        p.wait_for_selector('#success')
        ref = self.db.execute('SELECT reference FROM bookings').fetchone()[0]
        self.assertEqual(p.inner_text('#successReference'),ref)
        self.assertIsNone(self.draft())
        self.assert_one()

    def test_not_received_reload_reuses_token_and_requires_document(self):
        p = self.p
        self.fill_valid()
        key = self.interrupt(False)
        p.reload()
        self.ready()
        self.assertEqual(p.input_value('[name=reference]'),key)
        p.click('#submitButton')
        self.assertIn('reselect',p.inner_text('#feedback'))
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM bookings').fetchone()[0], 0)
        self.attach()
        p.click('#submitButton')
        p.wait_for_selector('#success')
        self.assertEqual(self.db.execute('SELECT request_key FROM bookings').fetchone()[0], key)
        self.assert_one()

    def test_changed_draft_never_claims_edits_saved(self):
        p = self.p
        self.fill_valid()
        self.interrupt(True)
        p.fill('[name=remarks]', 'Latest change')
        p.evaluate('saveDraft()')
        p.reload()
        self.ready()
        self.assertTrue(p.is_hidden('#success'))
        self.assertIn('not saved',p.inner_text('#feedback'))
        self.assertEqual(p.input_value('[name=remarks]'),'Latest change')
        self.assertEqual(self.db.execute('SELECT remarks FROM bookings').fetchone()[0],'')
        self.assert_one()
    def test_guest_progress_and_collapsed_errors(self):
        p = self.p
        self.fill_valid()
        p.select_option('[name=guest_count]', '2')
        self.assertEqual(p.locator('#guestProgress').count(),1)
        self.assertIn('1/2', p.inner_text('#guestProgress'))
        self.assertIn('1', p.inner_text('#uploadTotal'))
        p.locator('.guest-card summary').last.click()
        p.click('#submitButton')
        self.assertEqual(p.evaluate('document.activeElement.name'), 'guests[1][passport_mode]')
        self.assertIn('Accompanying guest 1',p.inner_text('#feedback'))
        self.assertTrue(p.evaluate('document.documentElement.scrollWidth <= innerWidth'))
        p.select_option('[name=guest_count]', '1')
        self.assertIn('1/1',p.inner_text('#guestProgress'))
        p.fill('[name=departure]', self.data['arrival'])
        p.click('#submitButton')
        self.assertEqual(p.evaluate('document.activeElement.name'), 'departure')

    def test_combined_document_limit_across_guests(self):
        p = self.p
        self.fill_valid()
        p.select_option('[name=guest_count]', '2')
        p.select_option('[name="guests[1][passport_mode]"]', 'copy')
        p.evaluate('uploadLimits.total = 30')
        p.locator('input[type=file]').last.set_input_files(dict(name='demo2.pdf', mimeType='application/pdf', buffer=PDF))
        self.assertEqual(p.locator('#uploadTotal').count(), 1)
        self.assertTrue(p.locator('#uploadTotal').evaluate("e => e.classList.contains('over')"))
        p.select_option('[name=guest_count]', '1')
        self.assertFalse(p.locator('#uploadTotal').evaluate("e => e.classList.contains('over')"))
    def test_review_can_cancel_and_download_minimal_receipt(self):
        p = self.p
        self.fill_valid()
        self.confirm = False
        p.click('#submitButton')
        self.assertTrue(self.dialogs)
        for text in ['Test', '2027-01-09', '2027-01-11', 'Demo One']:
            self.assertIn(text, self.dialogs[-1])
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM bookings').fetchone()[0],0)
        self.confirm = True
        p.click('#submitButton')
        p.wait_for_selector('#success')
        with p.expect_download() as download:
            p.click('#saveReceipt')
        text = download.value.path().read_text()
        self.assertIn('Test', text)
        self.assertIn(p.inner_text('#successReference'), text)
        for secret in ['Demo One', 'demo.pdf', 'Demo Phone', p.input_value('[name=reference]')]:
            self.assertNotIn(secret, text)
    def test_stale_tab_cannot_restore_cleared_data(self):
        p = self.p
        self.start()
        other = p.context.new_page()
        other.on('dialog', lambda d:d.accept())
        other.goto(self.page_url)
        other.wait_for_function('!document.getElementById("submitButton").disabled')
        self.assertEqual(other.input_value('[name=remarks]'), 'Draft Demo')
        p.fill('[name=remarks]', 'Pending edit')
        other.click('#clearDraft')
        self.wait_draft(False)
        p.evaluate("window.dispatchEvent(new PageTransitionEvent('pagehide'))")
        self.assertIsNone(self.draft())
        self.assertEqual(p.input_value('[name=remarks]'), '')

    def test_stale_tab_cannot_overwrite_pending_request(self):
        p = self.p
        self.fill_valid()
        p.evaluate('saveDraft()')
        other = p.context.new_page()
        other.goto(self.page_url)
        other.wait_for_function('!document.getElementById("submitButton").disabled')
        key = self.interrupt(True)
        other.fill('[name=remarks]', 'Stale tab')
        other.evaluate("window.dispatchEvent(new PageTransitionEvent('pagehide'))")
        self.assertEqual(p.evaluate('async () => (await readDraft()).pending?.token.reference'), key)
    def test_immediate_reload_after_edit_does_not_mark_change_saved(self):
        p = self.p
        self.fill_valid()
        self.interrupt(True)
        p.fill('[name=remarks]', 'Changed immediately')
        p.reload()
        self.ready()
        self.assertFalse(p.is_visible('#success'))
        self.assertIn('not saved',p.inner_text('#feedback'))
        self.assertEqual(p.input_value('[name=remarks]'),'Changed immediately')
    def test_clear_and_leave_in_same_task(self):
        p = self.p
        self.start()
        with p.expect_navigation():
            p.evaluate("document.querySelector('#clearDraft').click(); location.reload()")
        self.ready()
        self.assertEqual(p.input_value('[name=remarks]'), '')
        self.assertIsNone(self.draft())