"""Loopback-only direct registration with a synthetic resolver."""
import os
import re
import unittest
from urllib.error import HTTPError
from urllib.request import urlopen

import test_guest
import test_guest_links


class DirectGuest(test_guest.Site):
    def setUp(self):
        super().setUp()
        test_guest_links.GuestLinks.link(self)
        self.direct = self.url + '?o=ABC123&lang=en'
        self.db.executescript("UPDATE hotels SET map_embed='https://www.google.com/maps/embed?pb=example';")
        (self.root/'hostex_direct.php').write_text("""<?php
        function hx_direct_resolve(mixed $code): ?array {
            file_put_contents('calls', 'x', FILE_APPEND);
            if(file_exists('offline'))throw new RuntimeException('PRIVATE');
            return in_array($code,['ABC123','ALT'],true)?invitation_resolve('demo123456789012'):null;
        }""")

    def test_page(self):
        with urlopen(self.direct) as page:
            html = page.read().decode()
            self.assertTrue('name="o" value="ABC123"' in html)
            self.assertEqual(page.headers['Referrer-Policy'], 'no-referrer')
            self.assertIn('no-store', page.headers['Cache-Control'])
            self.assertNotIn(self.r, html)
            self.assertNotIn('<iframe', html)
            self.assertIn('Registered: 0/2', html)

    def payload(self):
        with urlopen(self.direct) as page:
            fields = dict(re.findall(r'name="(reference|form_issued_at|form_signature|o)" value="(\w+)"', page.read().decode()))
        return dict(self.data, **fields)

    def test_binding_and_retry(self):
        first, second, extra = self.payload(), self.payload(), self.payload()
        stripped = {k:v for k,v in first.items() if k!='o'}
        for bad in [stripped, dict(stripped,r=self.r), dict(first,o='ALT'), dict(first,r=self.r),
                    dict(first,demo=self.r), dict(self.data,o='ABC123')]:
            self.assertFalse(self.post(bad,test_guest.PDF)[1]['ok'])
        calls = self.root/'calls'
        calls.write_text('')
        result = self.post(first,test_guest.PDF)[1]
        self.assertTrue(result['ok'])
        self.assertEqual(self.post(first,test_guest.PDF)[1],result)
        status = {k:first[k] for k in [*self.token,'o']}
        status['action']='status'
        self.assertTrue(self.post(status)[1]['received'])
        self.assertEqual(calls.read_text(), 'xxx')  # submit, replay, receipt
        self.assertEqual(self.post(second,test_guest.PDF)[1]['party']['left'],0)
        self.assertEqual(self.post(extra,test_guest.PDF)[0],409)
        (self.root/'offline').touch()
        for payload in (status,first):
            code, body = self.post(payload,test_guest.PDF if payload is first else None)
            self.assertEqual(code,503)
            self.assertNotIn('PRIVATE',body['error'])

    def test_failure(self):
        for param in ['o=', 'o[]=ABC123','o=ABC123&r='+self.r,'o=ABC123&demo=x','o=ABC123&hotel=one','o=bad&o=ABC123']:
            with self.assertRaises(HTTPError) as error:
                urlopen(self.url+'?'+param)
            error.exception.close()
        (self.root/'offline').touch()
        messages=set()
        for lang in ['zh','zh-TW','ja','ko','en']:
            with self.assertRaises(HTTPError) as error:
                urlopen(self.url+'?o=ABC123&lang='+lang)
            with error.exception as response:
                self.assertEqual(response.code,503)
                messages.add(response.read().decode().split('<title>')[1].split('</title>')[0])
        self.assertEqual(len(messages),5)
    @unittest.skipUnless(test_guest.sync_playwright, 'Requires Chromium and Playwright')
    def test_browser_receipt(self):
        with test_guest.sync_playwright() as pw:
            browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
            p = self.p = browser.new_page()
            p.set_default_timeout(3500)
            p.on('dialog', lambda dialog: dialog.accept())
            requests = []
            p.on('request', lambda req: requests.append(req))
            p.goto(self.direct)
            p.wait_for_function('!submitButton.disabled')
            self.assertEqual(p.input_value('[name=arrival]'), '2027-01-08T16:00')
            self.attach = lambda: test_guest.Browser.attach(self)
            for done in (1, 2):
                test_guest.Browser.fill_valid(self)
                test_guest.Browser.interrupt(self, True)
                stored = p.evaluate('JSON.stringify(sessionStorage)')
                for value in (self.r, 'ABC123', 'Demo One', 'demo.pdf'):
                    self.assertNotIn(value, stored)
                self.assertEqual(p.evaluate('indexedDB.databases()'), [])
                p.reload()
                p.wait_for_selector('#successReference')
                self.assertIn(f'{done}/2', p.inner_text('#partyProgress'))
                if done == 1:
                    p.click('#success a')
                    p.wait_for_selector('#submitButton')
            with p.expect_navigation():
                p.click('.languages a[href*="lang=ja"]')
            self.assertEqual(p.locator('html').get_attribute('lang'), 'ja')
            self.assertIn('o=ABC123', p.url)
            for req in requests:
                self.assertTrue(req.url.startswith(self.url))
                self.assertNotIn('ABC123', req.headers.get('referer',''))
            browser.close()