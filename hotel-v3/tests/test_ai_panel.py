import unittest, test_desk, html, os
import tempfile
from unittest.mock import patch

class Panel(unittest.TestCase):
    def setUp(self):
        secrets=tempfile.TemporaryDirectory()
        self.addCleanup(secrets.cleanup)
        env=patch.dict(os.environ,ARASHI_SECRET_DIR=secrets.name)
        env.start()
        self.addCleanup(env.stop)
        test_desk.Desk.setUp(self)
    php=test_desk.Desk.php
    get=test_desk.Desk.get
    def test_static_guide(self):
        self.assertNotIn('ai-brief',self.get('view=records'))
        view='view=integration&lang='
        self.assertNotIn('id="ai-copy"',self.get(view+'en'))
        marker='events-'+'a'*48+'.txt'
        setup="require 'app.php';require_once 'relay.php';"
        self.php(setup+"hx_store(['enabled'=>true,'base_url'=>'https://site.invalid/hotel/']+hx_config());"
                 +"relay_db(true)->exec(\"UPDATE state SET marker='"+marker+"', last_received=1700000000\");")
        for lang,label,warning in [('zh','复制 AI 配置说明','可信'),('ja','AI 設定手順をコピー','信頼'),('en','Copy AI setup instructions','trusted AI')]:
            page=self.get(view+lang).split('class="card ai-relay"')[1].split('</section>')[0]
            for word in (label,warning,'2023-','id="ai-url"','id="ai-copy"'):
                self.assertIn(word,page)
            brief=html.unescape(page.split('id="ai-brief"',1)[1].split('>',1)[1].split('</textarea>',1)[0])
            self.assertIn('number_of_guests',brief)
            for word in ['4.2.6','count-sync','site_pending','number_of_adults','number_of_children','number_of_infants','2/2','4/4','人数待核对']:
                self.assertIn(word,brief)
            self.assertIn({'zh':'只修改总人数','ja':'合計人数のみ','en':'total only'}[lang],brief)
            self.assertIn({'zh':'代表者','ja':'代表者','en':'representative'}[lang],brief)
            for word in [warning,'Hostex API','100','7','{{cf.registration_link}}','message_created','reservation_updated','429','503','registration_status','registration_progress','registration_remaining','15','floor','high','timestamp','304','conversation_id','message_id','stay_code','reservation_code','property_id','partial','{"url":"https://site.invalid/hotel/'+marker+'"}']:
                self.assertIn(word,brief)
            checks={'zh':('立即唤醒','自动回复','单个会话','每 10 分钟','禁止真实发送','回复判断'),
                    'ja':('即座に起動','自動返信','一つの会話','10分ごと','実送信禁止','返信可否'),
                    'en':('immediately wake','automatic replies','one thread','every 10 minutes','no live sends','reply decision')}
            for word in (*checks[lang], 'demo.42', 'conversation_id + message_id'):
                self.assertIn(word,brief)
            for word in {'zh':('进度回退','历史最高','不得重发'), 'ja':('登録人数の減少','過去の最高値','再送禁止'), 'en':('progress rollback','historical peak','do not resend')}[lang]:
                self.assertIn(word,brief)
            for word in ('progress:', 'cnt:', 'reg:', 'pending', 'verified', '1/3', '3/3', 'test_no_send'):
                self.assertIn(word,brief)
            self.assertNotIn('通知只用于提醒',brief)
            self.assertEqual(brief.split('events[]:\n')[1].splitlines(), [
                '{"id":int,"type":"message_created","conversation_id":str,"message_id":str,"timestamp":int}',
                '{"id":int,"type":"reservation_updated","timestamp":int,"reservation_code":str,"stay_code":str}',
            ])
            for word in {'zh': ('基线','回声','人工复核'), 'ja': ('基準値','再通知','手動確認'),
                         'en': ('baseline','echo','manual review')}[lang]:
                self.assertIn(word,brief)
            for retired in ('registration_changed','api/v1','Bearer','ACK','PATCH','bot_key','HKDF','AES','data-key-kind','<a ','src='):
                self.assertNotIn(retired,page)
        insecure=self.php("$_SERVER['HTTPS']='off';$_GET['view']='integration';$_SERVER['REQUEST_METHOD']='GET';require 'admin.php';")
        self.assertNotIn(marker,insecure)
        self.php(setup+"hx_store(['base_url'=>'http://site.invalid/']+hx_config());")
        self.assertNotIn(marker,self.get(view+'en'))

    def test_rotation_requires_enabled_and_csrf(self):
        self.allow_rejection=True
        view='view=integration&lang=en'
        post=dict(action='relay_rotate',csrf='demo')
        read="require 'app.php';require_once 'relay.php';echo relay_health()['marker'];"
        self.get(view,post)
        self.assertEqual(self.php(read),'')
        old='events-'+'a'*48+'.txt'
        self.php("require 'app.php';require_once 'relay.php';relay_db(true)->exec(\"UPDATE state SET marker='"+old+"'\");")
        self.get(view,dict(post,csrf='wrong'))
        self.assertEqual(self.php(read),old)
        self.get(view,post)
        new=self.php(read)
        self.assertRegex(new,r'^events-[0-9a-f]{48}[.]txt$')
        self.assertNotEqual(new,old)

    def test_order_resync_does_not_generate_local_notification(self):
        result=self.php("""require 'app.php';
        $db->exec("INSERT INTO invitations(hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at) VALUES(1,'hostex','A','DemoInviteToken1','2099-01-01','2099-01-02',3,4071000000);
        UPDATE invitations SET guest_count=3;");
        echo $db->querySingle('SELECT count(*) FROM hx_changed');
        $db->exec('BEGIN;UPDATE invitations SET guest_count=2;ROLLBACK;');
        echo $db->querySingle('SELECT count(*) FROM hx_changed');
        $db->exec('UPDATE invitations SET guest_count=2;');
        echo $db->querySingle('SELECT count(*) FROM hx_changed');""")
        # Hostex already owns resync; only its authenticated callback notifies the bot.
        self.assertEqual(result,'000')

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
    def test_copy_real_button(self):
        import test_desk_420
        if not test_desk_420.sync_playwright:self.skipTest('Chromium')
        setup="require 'app.php';require_once 'relay.php';"
        marker='events-'+'e'*48+'.txt'
        self.php(setup+"hx_store(['enabled'=>true,'base_url'=>'https://site.invalid/hotel/']+hx_config());"
                 +"relay_db(true)->exec(\"UPDATE state SET marker='"+marker+"'\");")
        p=test_desk_420.Desk420.browser_page(self)
        p.context.grant_permissions(['clipboard-read','clipboard-write'],origin=self.url.rstrip('/'))
        for lang in ('zh','ja','en'):
            html_page=self.get('view=integration&lang='+lang)
            p.route(self.url+'render-'+lang,lambda route:route.fulfill(content_type='text/html; charset=utf-8',body=html_page))
            p.goto(self.url+'render-'+lang)
            p.locator('#ai-copy').evaluate("el=>{for(let a=el;a;a=a.parentElement)if(a.tagName==='DETAILS')a.open=true}")
            p.bring_to_front();p.click('#ai-copy');p.wait_for_function("document.querySelector('#ai-copied').textContent.length>0")
            clip=p.evaluate('navigator.clipboard.readText()')
            self.assertEqual(clip,p.input_value('#ai-brief'))
            self.assertEqual(clip.splitlines().count('https://github.com/lanpili/hotel-registration/releases/download/v4.2.6/relay-client-4.2.6.zip'),1)
            self.assertIn({'zh':'参考客户端','ja':'参考クライアント','en':'Reference client'}[lang],clip)
            for word in (marker,'4.2.6','send-vacancy','retire_stay','property_id','send-cancelled',{'zh':'取消后','ja':'キャンセル後','en':'after cancellation'}[lang],{'zh':'重复姓名','ja':'同姓同名','en':'duplicate names'}[lang],'site_pending','count-sync'):self.assertIn(word,clip)
