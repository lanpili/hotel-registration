import os, unittest, subprocess
from pathlib import Path

class Controls(unittest.TestCase):
    def render(self):
        self.assertTrue(Path(__file__).resolve().parents[1].joinpath('key_controls.php').exists())
        return subprocess.check_output(['php','-r',"""
        function e($v){return htmlspecialchars($v);}
        function desk_text($a,$b,$c){return $c;}
        function key_available($kind,$id){return $id!==3;}
        $_SESSION=['csrf'=>'example'];require 'key_controls.php';
        key_once('SyntheticSecret');key_controls('read',2);key_controls('bot',1);key_controls('read',3);
        """],cwd=Path(__file__).resolve().parents[1],text=True)
    def test_mask(self):
        body=self.render()
        self.assertIn('type="password"',body)
        self.assertEqual(body.count('SyntheticSecret'),1)
        self.assertEqual(body.count('data-key-kind='),2)
        self.assertIn('Unavailable',body)
    @unittest.skipUnless(os.getenv('CHROMIUM'),'browser optional')
    def test_browser(self):
        from playwright.sync_api import sync_playwright
        with sync_playwright() as pw:
            b=pw.chromium.launch(executable_path=os.environ['CHROMIUM'],args=['--no-sandbox'])
            page=b.new_page(viewport={'width':375,'height':812})
            page.set_content(self.render())
            box=page.locator('[data-key-box]').first
            field=box.locator('input');toggle=box.locator('[data-toggle]')
            self.assertEqual(field.get_attribute('type'),'password')
            toggle.click();self.assertEqual(field.get_attribute('type'),'text')
            toggle.click();self.assertEqual(field.get_attribute('type'),'password')
            page.locator('[data-key-kind]').first.locator('[data-toggle]').click()
            self.assertTrue(page.locator('dialog').is_visible())
            page.keyboard.press('Escape');self.assertFalse(page.locator('dialog').is_visible())
            self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth'))
            b.close()