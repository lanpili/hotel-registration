"""Order-bound registration, isolated synthetic data only."""
import os
import re
import subprocess
import unittest
from urllib.request import urlopen

import test_guest
from test_guest import PDF, Site


class GuestLinks(Site):
    def test_signature_requires_same_invitation_and_revision(self):
        result = subprocess.check_output(['php', '-r', """
            require 'app.php';
            $key=str_repeat('A',32);$now=time();
            $invite=['id'=>2,'revision'=>1];
            $sig=registration_form_signature($key,1,$now,$invite);
            foreach([$invite,null,['id'=>3,'revision'=>1],['id'=>2,'revision'=>2]] as $scope)
                echo (int)valid_registration_form_token($key,1,$now,$sig,$now,$scope);
        """], cwd=self.root)
        self.assertEqual(result, b'1000')

    def link(self):
        self.db.executescript("""
            INSERT INTO invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
            SELECT 42,id,'demo','DO-NOT-SHOW','demo123456789012','2027-01-08','2027-01-11',2,4102444800
            FROM hotels WHERE slug='one';
        """)
        self.r='demo123456789012'
        self.link_url=self.url+'index.php?lang=en&r='+self.r

    def view(self):
        with urlopen(self.link_url, timeout=4) as page:
            return page.read().decode(), page.headers

    def test_contact_and_languages(self):
        self.link()
        self.db.executescript("""
            UPDATE hotels SET address='Example 123', phone='555-0000',
              map_url='https://www.google.com/maps/example',
              map_embed='https://www.google.com/maps/embed?pb=example' WHERE slug='one';
        """)
        for code, label in [('en','Registered: 0/2'), ('zh','已登记 0/2'), ('zh-TW','已登記 0/2'),
                            ('ko','총 2명 중 0명'), ('ja','2名中0名')]:
            with self.subTest(code=code):
                self.link_url = self.url+'index.php?lang='+code+'&r='+self.r
                doc, _ = self.view()
                for expected in (label, 'class="brand">Test', 'Example 123', '555-0000',
                                 'class="hotel-map"', 'referrerpolicy="no-referrer"'):
                    self.assertIn(expected, doc)
                self.assertNotIn('DO-NOT-SHOW', doc)

    def test_prefill(self):
        self.link()
        doc, headers = self.view()
        self.assertIn('name="arrival" value="2027-01-08T16:00"', doc)
        self.assertIn('name="departure" value="2027-01-11T11:00"', doc)
        self.assertEqual(headers['Referrer-Policy'], 'no-referrer')
        self.assertIn('name="r" value="'+self.r+'"', doc)
        counts = doc.split('name="guest_count"')[1].split('</select>')[0]
        self.assertIn('value="2" selected', counts)
        self.assertNotIn('value="3"', counts)
    def payload(self):
        doc, _ = self.view()
        fields = dict(re.findall(r'name="(reference|form_issued_at|form_signature|r)" value="([a-zA-Z0-9_-]+)"', doc))
        return dict(self.data, **fields)

    def test_hostex_dirty_local(self):
        import subprocess
        self.link()
        self.db.executescript("UPDATE invitations SET source='hostex' WHERE id=42;")
        first=self.payload()
        self.assertEqual(self.post(first, PDF)[0],200)
        def change(sql):
            subprocess.run(['php','-r',"require 'app.php';$db->exec(\""+sql+"\");"],cwd=self.root,check=True)
        def dirty():
            return self.db.execute('select invitation_id,generation from hostex_dirty').fetchall()
        self.assertTrue(self.db.execute("select 1 from sqlite_master where name='hostex_dirty'").fetchone())
        self.assertEqual(dirty(),[(42,1)])
        self.assertEqual(self.post(first, PDF)[0],200)
        self.assertEqual(dirty(),[(42,1)])
        change('UPDATE bookings SET guest_count=2')
        change('UPDATE bookings SET deleted_at=123')
        change('UPDATE bookings SET deleted_at=NULL')
        self.assertEqual(dirty(),[(42,4)])
        change('BEGIN; UPDATE bookings SET guest_count=1;ROLLBACK')
        self.assertEqual(dirty(),[(42,4)])

    def test_split_and_retry(self):
        self.link()
        first, second, extra = self.payload(), self.payload(), self.payload()
        self.assertFalse(self.post({k:v for k,v in first.items() if k!='r'}, PDF)[1]['ok'])
        self.assertFalse(self.post(dict(self.data, r=self.r), PDF)[1]['ok'])
        self.assertEqual(self.post(first, PDF)[0], 200)
        doc, _ = self.view()
        self.assertIn('Registered: 1/2', doc)
        self.assertNotIn('Demo One', doc)
        self.assertNotIn('DO-NOT-SHOW', doc)
        self.assertNotIn('value="2"', doc.split('name="guest_count"')[1].split('</select>')[0])
        result = self.post(second, PDF)
        self.assertEqual(result[0], 200)
        self.assertEqual(self.post(extra, PDF)[0], 409)
        self.assertEqual(self.post(second, PDF), result)
        self.assertNotIn('id="registration"', self.view()[0])
        status = {k:second[k] for k in (*self.token, 'r')}
        self.assertTrue(self.post(dict(status, action='status'))[1]['received'])
        self.assertEqual(self.db.execute('SELECT invitation_id,arrival FROM bookings').fetchall(), [(42,first['arrival'])]*2)
        self.assertEqual(self.db.execute('SELECT arrival FROM invitations').fetchone()[0], '2027-01-08')

    def test_revised_or_cancelled(self):
        self.link()
        old = self.payload()
        self.db.executescript('UPDATE invitations SET revision=revision+1;')
        self.assertFalse(self.post(old, PDF)[1]['ok'])
        fresh = self.payload()
        self.db.executescript("UPDATE invitations SET status='cancelled';")
        self.assertEqual(self.post(fresh, PDF)[0], 410)
        self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone()[0], 0)

    @unittest.skipUnless(test_guest.sync_playwright, 'Install Playwright and Chromium')
    def test_tab_receipt_and_privacy(self):
        self.link()
        with test_guest.sync_playwright() as pw:
            browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
            p = self.p = browser.new_page()
            p.set_default_timeout(3500)
            p.on('dialog', lambda dialog: dialog.accept())
            p.goto(self.link_url)
            p.wait_for_function('!submitButton.disabled')
            self.assertEqual(p.input_value('[name=guest_count]'), '2')
            self.assertTrue(p.is_hidden('#saveFiles'))
            self.attach = lambda: test_guest.Browser.attach(self)
            test_guest.Browser.fill_valid(self)
            key = test_guest.Browser.interrupt(self, True)
            stored = p.evaluate('JSON.stringify(sessionStorage)')
            self.assertIn(key, stored)
            for value in (self.r, 'Demo One', 'demo.pdf'):
                self.assertNotIn(value, stored)
            self.assertEqual(p.evaluate('indexedDB.databases()'), [])
            p.reload()
            p.wait_for_selector('#successReference')
            self.assertIn('1/2', p.inner_text('#partyProgress'))
            p.click('#success a')
            p.wait_for_selector('#submitButton')
            test_guest.Browser.fill_valid(self)
            test_guest.Browser.interrupt(self, True)
            p.reload()
            p.wait_for_selector('#successReference')
            self.assertIn('2/2', p.inner_text('#partyProgress'))
            self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone()[0], 2)
            p.evaluate("document.cookie='hotel_guest_lang=en; Path=/'")
            with p.expect_navigation():
                p.click('.languages a[href*="lang=ja"]')
            self.assertEqual(p.locator('html').get_attribute('lang'), 'ja')
            browser.close()
