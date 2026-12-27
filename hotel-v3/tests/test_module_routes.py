import test_desk
import unittest

class RealPanels(unittest.TestCase):
    setUp=test_desk.Desk.setUp
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_retired_sandbox(self):
        for lang in ('zh','ja','en'):
            html=self.get('view=integration&lang='+lang)
            self.assertIn('hostex_save',html)
            for label in ('module-sandbox','sandbox_create','虚拟订单测试','仮想予約テスト','Virtual orders'):
                self.assertNotIn(label,html)
        before=list(self.db.iterdump())
        for action in ('create','cleanup','cancel','reschedule'):
            result=self.php("register_shutdown_function(function(){echo http_response_code();});"
                "$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';"
                "$_POST=['csrf'=>'demo','action'=>'sandbox_"+action+"'];require 'admin.php';")
            self.assertEqual(result,'410')
        self.assertEqual(list(self.db.iterdump()),before)

class Routes(unittest.TestCase):
    def setUp(self):
        test_desk.Desk.setUp(self)
        for name in ['hostex','hostex_panel','hostex_sync']:
            code={'hostex_panel':'function hostex_panel():void{}','hostex':'function hx_config():array{return [];}'}.get(name,'')
            (self.site/(name+'.php')).write_text('<?php '+code)
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_panels(self):
        page=self.get('view=integration')
        for k in ['hostex','relay']:
            self.assertTrue('id="module-'+k+'"' in page,k)
            self.assertFalse('id="module-'+k+'"' in self.get())
    def test_access(self):
        for k in ['hostex','relay']:
            (self.site/(k+'_panel.php')).write_text('<?php function '+k+'_admin(string $a):void{file_put_contents("called",$a);} function '+k+'_panel():void{}')
            self.allow_rejection=True
            self.php("$_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'demo','action'=>'"+k+"_sample'];require 'admin.php';")
            self.assertFalse((self.site/'called').exists())
            self.get('view=integration',dict(csrf='demo',action=k+'_sample'))
            self.assertEqual((self.site/'called').read_text(),k+'_sample')
            (self.site/'called').unlink()