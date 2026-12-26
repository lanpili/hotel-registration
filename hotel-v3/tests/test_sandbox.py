"""Loopback only; Site creates a temporary synthetic installation."""
import json
import os
import re
import sqlite3
import subprocess
from urllib.error import HTTPError
from urllib.request import urlopen
from test_guest import Site, PDF, sync_playwright
import unittest


class Sandbox(Site):
    def admin(self, action, **values):
        post = dict(hotel_id=1, arrival='2027-01-10', departure='2027-01-12', guest_count='2')
        post.update(values)
        return subprocess.check_output(['php', '-d', 'session.save_path='+str(self.root), '-r', """
            $_POST=json_decode($argv[1],true); require 'app.php';
            require_once 'sandbox.php'; require_once 'sandbox_panel.php';
            if($argv[2])sandbox_admin('sandbox_'.$argv[2]);
            $_SESSION['csrf']='test';sandbox_panel();
        """, json.dumps(post), action], cwd=self.root).decode()

    def test_isolation(self):
        before = list(self.db.iterdump())
        token = re.search(r'demo=([\w-]+)', self.admin('create'))[1]
        url = self.url+'index.php?demo='+token
        with urlopen(url+'&lang=en') as page:
            doc = page.read().decode()
            self.assertIn('Test', doc)
            self.assertNotIn('type="file"', doc)
        with self.assertRaises(HTTPError) as expired:
            urlopen(self.url+'index.php?demo=missing&lang=ja')
        with expired.exception as response:
            self.assertEqual(response.headers.get('Content-Language'),'ja')
        for bad in ['&hotel=two','&r='+token,'&hotel_id=1']:
            with self.assertRaises(HTTPError) as error:
                urlopen(url+bad)
            error.exception.close()
            self.assertEqual(error.exception.code, 410)
        self.assertEqual(list(self.db.iterdump()), before)

    @unittest.skipUnless(sync_playwright, 'Requires Playwright')
    def test_split_retry_and_lifecycle(self):
        before = list(self.db.iterdump())
        token = re.search(r'demo=([\w-]+)', self.admin('create'))[1]
        url = self.url+'index.php?demo='+token
        path = self.root/'private'/'sandbox'/token
        with sync_playwright() as pw:
            browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
            page = browser.new_page()
            page.set_default_timeout(3000)
            page.on('dialog', lambda dialog: dialog.accept())
            errors=[]
            page.on('pageerror', lambda error: errors.append(error))
            for lang in ['ja','zh','zh-TW','ko','en']:
                page.goto(url+'&lang='+lang)
                self.assertEqual(page.locator('html').get_attribute('lang'), 'zh-CN' if lang=='zh' else lang)
                self.assertEqual(page.locator('input[type=file]').count(), 0)
            page.select_option('[name=guest_count]', '1')
            self.assertEqual(page.input_value('[name="guests[0][name]"]'), 'Demo 1')
            data = page.evaluate('Object.fromEntries(new FormData(document.querySelector("form")))')
            data['upload_count']='0'
            self.assertEqual(self.post(data, PDF)[0], 410)
            self.assertEqual(self.post(dict(data,remarks='blocked'))[0], 422)
            self.assertEqual(self.post(dict(data,**{'guests[0][passport]':'blocked'}))[0],422)
            page.click('#submitButton')
            page.wait_for_selector('#success')
            receipt = page.inner_text('#successReference')
            self.assertEqual(self.post(data)[1]['reference'],receipt)
            status = {key:data[key] for key in ('demo','hotel','lang','reference','form_signature','form_issued_at')}
            self.assertEqual(self.post(dict(status,action='status'))[1]['reference'],receipt)
            stripped = dict(data)
            del stripped['demo']
            self.assertGreaterEqual(self.post(stripped)[0],400)
            self.assertGreaterEqual(self.post(dict(data,hotel='two'))[0],400)
            page.click('#success a')
            page.wait_for_selector('#registration')
            self.admin('reschedule',token=token,departure='2027-01-14')
            self.assertGreaterEqual(self.post(data)[0],400)
            page.reload()
            self.assertEqual(page.input_value('[name=departure]'),'2027-01-14T11:00')
            page.click('#submitButton')
            page.wait_for_selector('#success')
            self.assertEqual(page.evaluate('indexedDB.databases()'), [])
            with sqlite3.connect(path/'hotel.sqlite') as db:
                self.assertEqual(db.execute('select count(*) from bookings').fetchone()[0],2)
                self.assertEqual(db.execute('select name from hotels').fetchall(),[('Test',)])
            db.close()
            self.admin('cancel',token=token)
            self.assertEqual(page.reload().status,410)
            self.admin('cleanup')
            self.assertFalse(path.exists())
            self.assertEqual(page.reload().status,410)
            self.assertEqual(errors,[])
            browser.close()
        self.assertEqual(list(self.db.iterdump()),before)

    def test_expiry_and_locked_cleanup(self):
        token = re.search(r'demo=([\w-]+)', self.admin('create'))[1]
        path = self.root/'private'/'sandbox'/token
        url = self.url+'index.php?demo='+token
        import time
        self.assertAlmostEqual(int((path/'expires').read_text()), time.time()+86400, delta=5)
        (path/'expires').write_text('1')
        with self.assertRaises(HTTPError) as error:
            urlopen(url)
        error.exception.close()
        self.assertFalse(path.exists())
        token = re.search(r'demo=([\w-]+)', self.admin('create'))[1]
        path = path.parent/token
        php = ['php','-d','session.save_path='+str(self.root),'-r']
        with subprocess.Popen(php+["""
            $_SERVER['SCRIPT_NAME']='index.php'; $_GET['demo']=$argv[1];require 'app.php';
            echo "ready\n";fgets(STDIN);echo registration_token_secret();
        """,token],cwd=self.root,stdin=subprocess.PIPE,stdout=subprocess.PIPE) as guest:
            self.assertEqual(guest.stdout.readline(), b'ready\n')
            with subprocess.Popen(php+["require 'app.php'; require_once 'sandbox.php';sandbox_admin('sandbox_cleanup');"],cwd=self.root) as cleanup:
                try:
                    with self.assertRaises(subprocess.TimeoutExpired):
                        cleanup.wait(.25)
                    self.assertTrue(path.exists())
                finally:
                    self.assertEqual(len(guest.communicate(b'end\n',timeout=3)[0]),64)
                self.assertEqual(cleanup.wait(3),0)
        self.assertFalse(path.exists())


class AdminSandbox(unittest.TestCase):
    from test_desk import Desk
    setUp, php, get = Desk.setUp, Desk.php, Desk.get

    def test_real_admin(self):
        before = list(self.db.iterdump())
        self.get('view=integration',dict(action='sandbox_create',csrf='demo',hotel_id=2,
                 arrival='2027-01-01',departure='2027-01-02',guest_count=12))
        for lang in ('en','zh','ja'):
            doc=self.get('view=integration&lang='+lang)
            self.assertIn('?demo=', doc)
            self.assertIn('Other · 0/12',doc)
        self.get('view=integration',dict(action='sandbox_cleanup',csrf='demo'))
        self.assertNotIn('?demo=', self.get('view=integration'))
        self.assertEqual(list(self.db.iterdump()),before)
