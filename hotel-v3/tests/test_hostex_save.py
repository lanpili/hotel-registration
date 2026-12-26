import subprocess, time, os, unittest
import test_desk

class SaveAndSync(unittest.TestCase):
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def setUp(self):
        test_desk.Desk.setUp(self)
        (self.site/'hostex.php').write_text("""<?php
function hx_dir(bool $create){return PRIVATE_DIR;}
function hx_config(){return json_decode(file_get_contents('settings.json'),true);}
function hx_store($c){file_put_contents('settings.json',json_encode($c));}
function hx_api($method,$path,$params=[]){
 if (!file_exists('called')) {touch('called');usleep(700000);}
 return ['reservations'=>[]];
}
""")
        (self.site/'settings.json').write_text('{"enabled":true,"direct":false,"progress":false,"tags":false,"properties":[],"mapping":[],"token":"fake","secret":"fake","webhook_id":1,"base_url":"https://site.invalid/"}')
        self.view='view=integration'
        self.get(self.view,dict(csrf='demo',action='hostex_progress',progress='1',tags='1'))

    def test_save_then_sync(self):
        # Emulate FPM returning the settings GET while shutdown work is still running.
        code="session_id('desk');$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';$_GET['view']='integration';require 'admin.php';"
        with subprocess.Popen(['php','-d','session.save_path='+str(self.site),'-r',code],cwd=self.site,stdout=subprocess.DEVNULL) as p:
            for _ in range(150):
                if p.poll() is not None or (self.site/'called').exists():break
                time.sleep(.01)
            self.allow_rejection=True
            response=self.get(self.view,dict(csrf='demo',action='hostex_sync_now'))
            self.assertFalse('正在处理其他任务' in response or 'Another task is running' in response or '処理中です' in response,'hostex_busy')
            self.assertEqual(len(response),0,'Expected sync redirect, got an error page')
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
                self.assertLessEqual(max(box['width'],box['height']),24)
                a,b=[page.locator('button[value=hostex_'+x+']').bounding_box() for x in ['progress','sync_now']]
                self.assertGreaterEqual(b['y']-a['y']-a['height'],10)
                self.assertTrue(page.locator('#module-hostex').evaluate('e=>e.scrollWidth<=e.clientWidth+1'))
            browser.close()
