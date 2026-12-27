"""Temporary hotels, no production access."""
import unittest,re
import test_party,test_guest,test_desk,test_desk_420

class Changes(unittest.TestCase):
    for method in ('setUp','sql','php','link','payload','post','admin_start','admin_request'):
        locals()[method]=getattr(test_party.Party,method)
    def test_before_after(self):
        self.link();self.admin_start()
        a=self.payload();a['guests[0][passport]']='DONTEXPOSE123';a['guests[0][address]']='Earlier <b>unsafe</b>'
        self.assertEqual(self.post(a,test_guest.PDF)[0],200)
        b=self.payload(True);b['guests[0][address]']='Later Road'
        self.assertEqual(self.post(b,test_guest.PDF)[0],200)
        page=self.admin_request();self.assertIn('class="party-changes"',page)
        change=page.split('class="party-changes"',1)[1].split('</table>',1)[0]
        for item in ['Earlier &lt;b&gt;unsafe&lt;/b&gt;', 'Later Road','Before','After','Documents','>1<','>2<']:
            self.assertIn(item,change)
        self.assertNotIn('DONTEXPOSE',change)
        self.admin_request('party_reopen');self.assertIn('Operator',self.admin_request())
    def test_review(self):
        self.link();self.admin_start();self.assertEqual(self.post(self.payload(True),test_guest.PDF)[0],200)
        self.assertEqual(self.php("echo isset(desk_flags()['review'])?'yes':'no';"),'yes')
        query="echo count(rows('SELECT * FROM '.roster_bookings_sql().' b WHERE b.hotel_id=:hotel AND '.desk_flag_sql('review'),['hotel'=>1]));"
        self.assertEqual(self.php(query),'1')
        self.db.executescript('UPDATE invitations SET guest_count=1;')
        self.assertEqual(self.php(query),'0')
        self.admin_request('party_reopen');self.assertEqual(self.php(query),'1')

class Scroll(unittest.TestCase):
    setUp=test_desk.Desk.setUp
    php=test_desk.Desk.php
    browser_page=test_desk_420.Desk420.browser_page
    @unittest.skipUnless(test_desk_420.sync_playwright,'Chromium')
    def test_exact_scroll(self):
        for i in range(1,11):
            self.db.execute("insert into bookings(id,reference,hotel_id,arrival,departure,guest_count,created_at) values (?,?,1,'2027-01-01T16:00','2027-01-03T11:00',1,'')",(i,'Example'+str(i)))
            self.db.execute("insert into guests(booking_id,name,nationality,address,contact) values (?,'Demo','Japan','Test','Test')",(i,))
        self.db.commit();p=self.browser_page();p.goto(self.url+'admin.php?view=records&hotel_id=1&lang=en')
        a=p.locator('article.record a[href*="view=edit"]').nth(5)
        a.evaluate("a=>a.scrollIntoView({block:'center'})");p.wait_for_timeout(250)
        y=p.evaluate('scrollY');self.assertGreater(y,100);a.click()
        p.locator('.desk-back').click();p.wait_for_timeout(350)
        self.assertAlmostEqual(p.evaluate('scrollY'),y,delta=2)
        self.assertLessEqual(p.evaluate('document.documentElement.scrollWidth'),390)
