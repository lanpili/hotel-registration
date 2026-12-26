"""Exercise the real invitation endpoint and registration page on the same nested test site."""
import hashlib
import json
import os
import secrets
import shutil
import socket
import subprocess
import time
import unittest
from urllib.request import Request, urlopen
from urllib.parse import urljoin
from urllib.error import HTTPError
import test_guest


class InvitationFlow(test_guest.Site):
    @unittest.skipUnless(test_guest.sync_playwright, 'Requires Chromium and Playwright')
    def test_issue_to_registration(self):
        secret, bearer = secrets.token_hex(32), secrets.token_hex(24)
        self.db.executescript("""
            UPDATE hotels SET name='Sample House',address='Example Street',phone='555-0101',map_url='https://maps.google.com/' WHERE id=2;
            INSERT INTO settings VALUES('default_hotel_id','1'),('integration_api','1');
        """)
        self.db.execute("INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,read_names) VALUES(?,'[2]','',1)",
                        (hashlib.sha256(bearer.encode()).hexdigest(),))
        self.db.commit()
        shutil.copytree(test_guest.ROOT/'api',self.root/'api')
        # The PHP development server has no TLS. Simulate the HTTPS flag on loopback only.
        (self.root/'fixture.php').write_text("<?php $_SERVER['HTTPS']='on';")
        www=self.root/'www'
        www.mkdir()
        (www/'stay').symlink_to(self.root,target_is_directory=True)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            addr='127.0.0.1:'+str(sock.getsockname()[1])
        server=subprocess.Popen(['php','-d','session.save_path='+str(self.root),'-d','auto_prepend_file='+str(self.root/'fixture.php'),'-S',addr,'-t',str(www)],cwd=self.root,stderr=subprocess.DEVNULL,env=dict(os.environ,ARASHI_INVITATION_KEY=secret))
        self.addCleanup(server.wait,4)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',int(addr.split(':')[1])),timeout=1):
                    break
            except OSError:
                time.sleep(.025)
        base='http://'+addr+'/stay/'
        headers={'Authorization':'Bearer '+bearer,'Content-Type':'application/json'}
        def api(path,data=None):
            req=Request(base+path,headers=headers)
            if data:
                req.add_header('X-Invitation-Key',secret)
                req.data=json.dumps(data).encode()
            with urlopen(req,timeout=5) as r:
                return json.load(r)['data']
        order=dict(hotel_id=2,source='demo',order_id='O-123')
        issued=api('invitation_api.php',dict(order,arrival='2099-01-01',departure='2099-01-04',guest_count=2))
        self.assertRegex(issued['url'],r'^/stay/\?r=[\w-]{16}$')
        url=urljoin(base,issued['url'])
        with test_guest.sync_playwright() as pw:
            browser=pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
            p=self.p=browser.new_page(viewport={'width':390,'height':844})
            p.set_default_timeout(4500)
            p.on('dialog',lambda d:d.accept())
            for width in (320,390,1024):
                p.set_viewport_size({'width':width,'height':844})
                for lang,expected in [('zh','zh-CN'),('zh-TW','zh-TW'),('en','en'),('ko','ko'),('ja','ja')]:
                    p.set_extra_http_headers({'Accept-Language':lang})
                    self.assertEqual(p.goto(url).status,200)
                    p.wait_for_function('!submitButton.disabled')
                    self.assertEqual(p.locator('html').get_attribute('lang'),expected)
                    self.assertLessEqual(p.evaluate('document.documentElement.scrollWidth'),width)
                    self.assertIn('Sample House',p.inner_text('body'))
                    self.assertIn('Example Street',p.inner_text('body'))
                    self.assertEqual(p.input_value('[name=hotel]'),'two')
                    self.assertEqual(p.input_value('[name=arrival]'),'2099-01-01T16:00')
                    self.assertEqual(p.input_value('[name=guest_count]'),'2')
            self.data.update(arrival='2099-01-02T17:00',departure='2099-01-05T09:00')
            self.attach=lambda:test_guest.Browser.attach(self)
            test_guest.Browser.fill_valid(self)
            p.click('#submitButton')
            p.wait_for_selector('#success')
            ref=p.inner_text('#successReference')
            browser.close()
        detail=self.db.execute("""SELECT b.arrival,b.departure,i.order_id FROM bookings b
            JOIN invitations i ON i.id=b.invitation_id AND i.hotel_id=b.hotel_id
            WHERE b.reference=? AND b.hotel_id=2""",(ref,)).fetchone()
        self.assertEqual(detail,('2099-01-02T17:00','2099-01-05T09:00','O-123'))
        with self.assertRaises(HTTPError) as gone:
            api('api/v1/registrations.php?registration_id='+ref)
        with gone.exception as response:
            self.assertEqual((response.code,response.read()),(410,b''))
        progress=api('invitation_api.php?hotel_id=2&source=demo&order_id=O-123')
        self.assertEqual((progress['progress'],progress['arrival'],progress['departure']),(1,'2099-01-01','2099-01-04'))
        self.assertIsNone(self.db.execute("SELECT 1 FROM sqlite_master WHERE name='integration_outbox'").fetchone())
        api('invitation_api.php',dict(order,action='cancel'))
        with self.assertRaises(HTTPError) as ctx:
            urlopen(url,timeout=5)
        self.assertEqual(ctx.exception.code,410)
        ctx.exception.close()
        self.assert_one()