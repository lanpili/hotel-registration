import unittest, test_desk, re, html

class Panel(unittest.TestCase):
    setUp=test_desk.Desk.setUp
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_guide_and_permissions(self):
        self.assertNotIn('ai-brief',self.get('view=records'))
        for lang, label in [('zh','复制 AI 配置说明'),('ja','AI 設定手順をコピー'),('en','Copy AI setup instructions')]:
            page=self.get('view=integration&lang='+lang)
            self.assertTrue(label in page,label)
            self.assertIn('id="module-attendance"',page)
            brief=html.unescape(page.split('id="ai-brief"',1)[1].split('>',1)[1].split('</textarea>',1)[0])
            for word in ['relay_api.php','attendance_api.php','{{cf.registration_link}}','message_created','registration_changed','429','503','Bearer','15','ack']:
                self.assertIn(word,brief)
            self.assertNotIn('value="demo"',brief)
    def test_admin_guard(self):
        self.allow_rejection=True
        for prefix in ('relay','attendance'):
            for auth,secure,csrf,expected in [(False,True,'demo',False),(True,False,'demo',False),(True,True,'bad',False),(True,True,'demo',True)]:
                (self.site/(prefix+'.php')).write_text('<?php function '+prefix+'_admin(string $action):void{touch("testcalled");} function '+prefix+'_panel():void{}')
                (self.site/'relay_panel.php').write_text('<?php')
                other='attendance' if prefix=='relay' else 'relay'
                (self.site/(other+'.php')).write_text('<?php function '+other+'_panel():void{}')
                with (self.site/'attendance.php').open('a') as fp:fp.write(' function attendance_watch($db):void{}')
                self.php("$_SERVER['HTTPS']='"+('on' if secure else 'off')+"';$_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'"+csrf+"','action'=>'"+prefix+"_sample'];"+('' if auth else "session_id('anonymous');")+"require 'admin.php';")
                flag=self.site/'testcalled'
                self.assertEqual(flag.exists(),expected)
                flag.unlink(missing_ok=True)
