import os, unittest
import test_desk
import tempfile
from unittest.mock import patch

class SaveAndSync(unittest.TestCase):
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def setUp(self):
        secrets=tempfile.TemporaryDirectory()
        self.addCleanup(secrets.cleanup)
        env=patch.dict(os.environ,ARASHI_SECRET_DIR=secrets.name)
        env.start()
        self.addCleanup(env.stop)
        test_desk.Desk.setUp(self)
        (self.site/'hostex.php').write_text("""<?php
function hx_dir(bool $create){return PRIVATE_DIR;}
function hx_config(){return json_decode(file_get_contents('settings.json'),true);}
function hx_store($c){file_put_contents('settings.json',json_encode($c));}
function hx_api($method,$path,$params=[]){
 touch('called');
 return ['reservations'=>[]];
}
""")
        (self.site/'settings.json').write_text('{"enabled":true,"direct":false,"progress":false,"tags":false,"properties":[],"mapping":[],"token":"fake","secret":"fake","webhook_id":1,"base_url":"https://site.invalid/"}')
        self.view='view=integration'
        self.get(self.view,dict(csrf='demo',action='hostex_progress',progress='1',tags='1'))

    def test_pending_legacy_guard(self):
        import json
        from pathlib import Path
        grant=Path(os.environ['ARASHI_SECRET_DIR'])/'bot-v1.json'
        grant.write_text(json.dumps(dict(hash='b'*64,scopes=['relay'])))
        setup="require 'app.php';require_once 'relay.php';"
        self.php(setup+"relay_db(true)->exec(\"UPDATE state SET marker='relay-"+'a'*48+".txt'\");")
        page=self.get(self.view)
        self.assertTrue('value="relay_disable"' in page)
        self.assertFalse('value="relay_rotate"' in page)
        self.allow_rejection=True
        for action in ('hostex_disable','hostex_save','hostex_map'):
            self.get(self.view,dict(csrf='demo',action=action,token='replacement'))
            self.assertFalse((self.site/'called').exists())
            self.assertTrue(json.loads((self.site/'settings.json').read_text())['enabled'])
        self.get(self.view,dict(csrf='demo',action='relay_disable'))
        self.assertFalse(grant.exists())
        self.assertTrue('value="relay_enable"' in self.get(self.view))

    def test_subscription_and_static_config(self):
        suffix='abcdef01'*6
        self.php("require 'app.php';require_once 'relay.php';relay_db(true)->exec(\"UPDATE state SET marker='events-"+suffix+".txt'\");")
        page=self.get(self.view+'&lang=en')
        self.assertIn('value="relay_disable"',page)
        self.assertNotIn('value="relay_revoke"',page)
        self.assertIn('value="relay_rotate"',page)
        self.assertNotIn('Legacy queue',page)
        self.assertIn('The old URL will stop working immediately',page)
        self.assertIn('https://site.invalid/events-'+suffix+'.txt',page)
        self.assertNotIn('relay-'+suffix+'.txt',page)
        import html, json
        cfg=json.loads(next(line for line in html.unescape(page).splitlines() if line.startswith('{"url":')))
        self.assertEqual(cfg,dict(url='https://site.invalid/events-'+suffix+'.txt'))

    def test_save_then_sync(self):
        self.assertIn('data-hx-result="hostex_progress"',self.get(self.view))
        self.assertFalse((self.site/'called').exists())
        response=self.get(self.view,dict(csrf='demo',action='hostex_sync_now'))
        self.assertEqual(response,'','Expected sync redirect')
        self.assertTrue((self.site/'called').exists())
        self.assertIn('data-hx-result="hostex_sync_now"',self.get(self.view))

    @unittest.skipUnless(os.environ.get('CHROMIUM'),'Chromium not configured')
    def test_layout(self):
        from playwright.sync_api import sync_playwright
        doc=self.get(self.view)
        with sync_playwright() as pw:
            browser=pw.chromium.launch(executable_path=os.environ['CHROMIUM'],args=['--no-sandbox'])
            page=browser.new_page()
            page.set_content(doc)
            for css in ['app','desk']:page.add_style_tag(path=str(self.site/'assets'/(css+'.css')))
            for width in (375,1280):
                page.set_viewport_size(dict(width=width,height=860))
                box=page.locator('#module-hostex input[name=progress]').bounding_box()
                self.assertTrue(38<=box['width']<=54 and 22<=box['height']<=32)
                a,b=[page.locator('button[value=hostex_'+x+']').bounding_box() for x in ['progress','sync_now']]
                self.assertGreaterEqual(b['y']-a['y']-a['height'],10)
                self.assertTrue(page.locator('#module-hostex').evaluate('e=>e.scrollWidth<=e.clientWidth+1'))
            panel=page.locator('.hx-panel')
            self.assertEqual(panel.locator('details[open]').count(),0)
            panel.locator('.hx-command').evaluate('e=>e.closest("details").open=true')
            self.assertIn(str(self.site/'hostex_worker.php'),panel.locator('.hx-command').input_value())
            page.evaluate('Object.defineProperty(navigator,"clipboard",{value:{writeText:text=>window.copied=text}})')
            panel.locator('.hx-copy').click()
            self.assertEqual(page.evaluate('window.copied'),panel.locator('.hx-command').input_value())
            panel.locator('[name=progress]').uncheck()
            self.assertTrue(panel.locator('[name=tags]').is_disabled())
            self.assertFalse(panel.locator('[name=tags]').is_checked())
            page.evaluate('document.addEventListener("submit",e=>{e.preventDefault();window.action=new FormData(e.target,e.submitter).get("action")})')
            for action in ('hostex_progress','hostex_sync_now'):
                button=panel.locator('button[value='+action+']')
                button.click()
                self.assertEqual(button.inner_text(),button.get_attribute('data-busy'))
                self.assertEqual(page.evaluate('window.action'),action)
                page.evaluate('window.dispatchEvent(new Event("pageshow"))')
            browser.close()

    @unittest.skipUnless(os.environ.get('CHROMIUM'),'Chromium not configured')
    def test_guide_and_disable(self):
        marker='events-'+'b'*48+'.txt'
        self.php("require 'app.php';require_once 'relay.php';relay_db(true)->exec(\"UPDATE state SET marker='"+marker+"'\");")
        from playwright.sync_api import sync_playwright
        with sync_playwright() as pw:
            browser=pw.chromium.launch(executable_path=os.environ['CHROMIUM'],args=['--no-sandbox'])
            for lang in ('zh','ja','en'):
                page=browser.new_page()
                page.set_content(self.get(self.view+'&lang='+lang))
                for css in ('app','desk'):page.add_style_tag(path=str(self.site/'assets'/(css+'.css')))
                panel=page.locator('.hx-panel')
                self.assertEqual(panel.locator('.hx-message').count(),1)
                danger=panel.locator('[value=hostex_disable]')
                self.assertFalse(danger.is_visible())
                self.assertEqual(danger.text_content(),{
                    'zh':'停用 Hostex 订单同步','ja':'Hostex 予約同期を停止','en':'Disable Hostex reservation sync'}[lang])
                panel.locator('details').evaluate_all('nodes=>nodes.forEach(n=>n.open=true)')
                page.evaluate('Object.defineProperty(navigator,"clipboard",{value:{writeText:text=>window.copied=text}})')
                page.evaluate('document.addEventListener("submit",e=>{window.allowed=!e.defaultPrevented;e.preventDefault()})')
                answers=[]
                page.on('dialog',lambda d:d.accept() if answers.pop(0) else d.dismiss())
                for width in (375,1280):
                    page.set_viewport_size(dict(width=width,height=860))
                    self.assertTrue(panel.evaluate('e=>e.scrollWidth<=e.clientWidth+1'))
                    progress=panel.locator('[name=progress]')
                    self.assertTrue(38<=progress.bounding_box()['width']<=54)
                    panel.locator('.hx-option').first.click(position={'x':85,'y':23})
                    self.assertFalse(progress.is_checked())
                    progress.press('Space')
                    self.assertTrue(progress.is_checked())
                    page.locator('#module-relay #ai-copy').click()
                    self.assertEqual(page.evaluate('window.copied'),page.locator('#ai-brief').input_value())
                    copied=page.evaluate('window.copied')
                    self.assertIn('{"url":"https://site.invalid/'+marker+'"}',copied)
                    self.assertIn('{"id":int,"type":"reservation_updated","timestamp":int,"reservation_code":str,"stay_code":str}',copied.splitlines())
                    self.assertNotIn('registration_changed',copied)
                    page.locator('#ai-copy-url').click()
                    self.assertEqual(page.evaluate('window.copied'),'https://site.invalid/'+marker)
                    answers.append(False)
                    page.locator('[value=relay_rotate]').click()
                    self.assertFalse(answers)
                    self.assertFalse(page.evaluate('window.allowed'))
                    self.assertTrue(page.locator('#module-relay').evaluate('e=>e.scrollWidth<=e.clientWidth+1'))
                    panel.locator('.hx-copy').click()
                    self.assertEqual(page.evaluate('window.copied'),panel.locator('.hx-command').input_value())
                    for key in ('message','variable'):
                        panel.locator('.hx-copy-'+key).click()
                        value=page.evaluate('window.copied')
                        self.assertEqual(value,panel.locator('.hx-'+key).input_value())
                        self.assertIn('{{cf.registration_link}}',value.splitlines())
                    for choices in ([False],[True,False],[True,True]):
                        answers.extend(choices)
                        danger.click()
                        self.assertFalse(answers)
                        self.assertEqual(page.evaluate('window.allowed'),all(choices))
                page.close()
            browser.close()