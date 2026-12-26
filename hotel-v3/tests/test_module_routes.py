import test_desk
import unittest

class RealPanels(unittest.TestCase):
    setUp=test_desk.Desk.setUp
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_simulated_orders_without_hostex(self):
        import re
        view='view=integration'
        def post(action,**kwargs):
            self.get(view,dict(csrf='demo',action='sandbox_'+action,**kwargs))
        def links():
            return set(re.findall(r'\?demo=([a-zA-Z0-9_-]{16})',self.get(view)))
        self.assertIn('hostex_save',self.get(view))
        for h in (1,2):
            post('create',hotel_id=h,arrival='2031-05-01',departure='2031-05-03',guest_count=h)
            self.assertEqual(len(links()),h)
        self.assertEqual(self.db.execute('SELECT count(*) FROM invitations').fetchone()[0],0)
        post('cleanup')
        self.assertFalse(links())
        self.assertFalse((self.site/'private/hostex.sqlite').exists())

class Routes(unittest.TestCase):
    def setUp(self):
        test_desk.Desk.setUp(self)
        for name in ['sandbox','sandbox_panel','hostex','hostex_panel','hostex_sync']:
            code={'sandbox_panel':'function sandbox_panel():void{}','hostex_panel':'function hostex_panel():void{}','hostex':'function hx_config():array{return [];}'}.get(name,'')
            (self.site/(name+'.php')).write_text('<?php '+code)
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_panels(self):
        page=self.get('view=integration')
        for k in ['sandbox','hostex','relay']:
            self.assertTrue('id="module-'+k+'"' in page,k)
            self.assertFalse('id="module-'+k+'"' in self.get())
    def test_access(self):
        for k in ['sandbox','hostex','relay']:
            (self.site/(k+'_panel.php')).write_text('<?php function '+k+'_admin(string $a):void{file_put_contents("called",$a);} function '+k+'_panel():void{}')
            self.allow_rejection=True
            self.php("$_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'demo','action'=>'"+k+"_sample'];require 'admin.php';")
            self.assertFalse((self.site/'called').exists())
            self.get('view=integration',dict(csrf='demo',action=k+'_sample'))
            self.assertEqual((self.site/'called').read_text(),k+'_sample')
            (self.site/'called').unlink()