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
            self.assertNotIn('id="module-attendance"',page)
            self.assertNotIn('attendance_api.php',page)
            brief=html.unescape(page.split('id="ai-brief"',1)[1].split('>',1)[1].split('</textarea>',1)[0])
            for word in ['api/v1/registrations.php?route=relay','number_of_guests','{{cf.registration_link}}','message_created','registration_changed','429','503','Bearer','15','ack']:
                self.assertIn(word,brief)
            self.assertNotIn('value="demo"',brief)
    def test_resync_signal(self):
        result=self.php("""require 'app.php';
        $db->exec("INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at) VALUES(1,'hostex','A','DemoInviteToken1','2099-01-01','2099-01-02',3,4071000000);
        UPDATE invitations SET guest_count=3;");
        echo $db->querySingle('SELECT count(*) FROM hx_changed');
        $db->exec('BEGIN;UPDATE invitations SET guest_count=2;ROLLBACK;');
        echo $db->querySingle('SELECT count(*) FROM hx_changed');
        $db->exec('UPDATE invitations SET guest_count=2;');
        echo $db->querySingle('SELECT count(*) FROM hx_changed');""")
        self.assertEqual(result,'001')

    def test_admin_guard(self):
        self.allow_rejection=True
        for prefix in ('relay',):
            for auth,secure,csrf,expected in [(False,True,'demo',False),(True,False,'demo',False),(True,True,'bad',False),(True,True,'demo',True)]:
                (self.site/(prefix+'.php')).write_text('<?php function '+prefix+'_admin(string $action):void{touch("testcalled");} function '+prefix+'_panel():void{}')
                (self.site/'relay_panel.php').write_text('<?php')
                self.php("$_SERVER['HTTPS']='"+('on' if secure else 'off')+"';$_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'"+csrf+"','action'=>'"+prefix+"_sample'];"+('' if auth else "session_id('anonymous');")+"require 'admin.php';")
                flag=self.site/'testcalled'
                self.assertEqual(flag.exists(),expected)
                flag.unlink(missing_ok=True)