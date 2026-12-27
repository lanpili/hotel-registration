"""Back-office regressions: isolated copies, synthetic stays and local sessions only."""
import os
import re
import socket
import subprocess
import time
import unittest
import zipfile
from html import unescape
from urllib.parse import urlsplit
from xml.etree import ElementTree

import test_desk

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    sync_playwright = None


class Desk420(unittest.TestCase):
    setUp = test_desk.Desk.setUp
    php = test_desk.Desk.php
    get = test_desk.Desk.get
    stays = test_desk.Desk.stays
    linked = test_desk.Desk.linked

    def roster(self, params):
        return self.php("$_SERVER['REQUEST_METHOD']='GET';parse_str('" + params +
                        "',$_GET);require 'roster_export.php';")

    def test_party_hooks_use_authenticated_admin_and_selected_property(self):
        source = (self.site / 'admin.php').read_text()
        post = source.split('csrf();', 1)[1].split('require_admin();', 1)[1].split('$authorized=admin();', 1)[0]
        self.assertTrue("in_array($action,['party_reopen','party_rotate'],true)" in post and
                        'party_admin_action($action)' in post)
        listing = source.split('desk_filters($filters', 1)[1]
        self.assertTrue('party_drafts((int)$selectedHotelId)' in listing.split('foreach($records as $booking)', 1)[0])
        self.assertTrue('party_admin_card($booking)' in listing.split('foreach($records as $booking)', 1)[1])
        self.php("require 'app.php';desk_log('party_rotate',1,1);desk_log('party_reopen',1,1);")
        self.assertEqual(self.db.execute('select action from admin_audit order by id').fetchall(),
                         [('party_rotate',), ('party_reopen',)])
        for lang in ('zh', 'ja', 'en'):
            self.assertNotIn('<strong>—</strong>', self.get('view=audit&lang=' + lang))

    def test_representative_capacity_tracks_filed_people_not_older_hostex_count(self):
        self.linked()
        self.db.executescript("""
            update invitations set guest_count=1,party_mode=1 where id=1;
            update bookings set invitation_id=null where id=2;
            update bookings set guest_count=2 where id=1;
            insert into guests(booking_id,name,nationality,address,contact) values(1,'Companion','Japan','Test','Test');
            update guests set sex='other',age=31,passport_mode='domestic',previous_place='A',next_place='B';
        """)
        self.allow_rejection = True
        fields = dict(nationality='Japan', contact='Test', address='Test', age='31', previous_place='A',
                      next_place='B', sex='other', passport_mode='domestic')
        form = dict(action='edit', id='1', hotel_id='1', csrf='demo', guest_count='2', room='Edited',
                    arrival='2025-01-09T16:00', departure='2025-01-11T11:00',
                    guests={'1': dict(fields, name='Leaving'), '4': dict(fields, name='Companion')})
        url = 'view=edit&hotel_id=1&id=1&lang=en'
        self.get(url, form)
        def row():
            return self.db.execute('select hotel_id,guest_count,room from bookings where id=1').fetchone()
        self.assertEqual(row(), (1, 2, 'Edited'))
        self.get(url, dict(form, room='Wrong hotel', target_hotel='2'))
        self.get(url, dict(form, room='Missing person', guest_count='3'))
        self.assertEqual(row(), (1, 2, 'Edited'))
        self.db.executescript('update bookings set guest_count=1 where id=1;')
        self.get(url, dict(form, room='Count fixed'))
        self.assertEqual(row(), (1, 2, 'Count fixed'))
        self.assertEqual(self.db.execute('select guest_count from invitations where id=1').fetchone(), (1,))

    def test_split_headcount_change_does_not_create_or_export_a_phantom_guest(self):
        self.linked()
        self.db.executescript('update bookings set invitation_id=null where id=2;')
        form = dict(action='edit', id='1', hotel_id='1', csrf='demo', guest_count='2', room='203',
                    arrival='2025-01-09T16:00', departure='2025-01-11T11:00',
                    guests={'1': dict(name='Leaving', nationality='Japan', contact='Test', address='Test', age='31',
                                      previous_place='A', next_place='B', sex='other', passport_mode='domestic')})
        warning = 'Changing the headcount alone does not register additional guests.'
        edited = self.get('view=edit&hotel_id=1&id=1&lang=en', form)
        self.assertTrue(warning in edited)
        self.assertEqual(self.db.execute('select count(*) from guests where booking_id=1').fetchone(), (1,))
        card = self.get('view=records&hotel_id=1&lang=en')
        self.assertTrue(warning in card and '2/2' not in card)
        preview = self.roster('hotel_id=1&start=2025-01-09&end=2025-01-09')
        self.assertEqual(preview.count('<td>Demo1</td>'), 1)
        self.assertIn('要確認：宿泊人数', preview)

    def test_duplicate_review_matches_effective_dates_and_names_within_hotel(self):
        self.stays()
        self.db.executescript("""
            update guests set name='  Mock  ' where booking_id=1;
            update guests set name='MOCK' where booking_id=2;
            update bookings set actual_arrival='2025-01-09T18:30',actual_departure='2025-01-11T08:30' where id=2;
            insert into bookings(id,reference,hotel_id,arrival,departure,guest_count,created_at)
                values (4,'DifferentHotel',2,'2025-01-11T16:00','2025-01-13T11:00',1,''),
                       (5,'SameNameOtherDay',1,'2025-01-09T16:00','2025-01-13T11:00',1,''),
                       (6,'OneSubmission',1,'2025-01-11T16:00','2025-01-13T11:00',2,'');
            insert into guests(booking_id,name,nationality,address,contact)
                values (4,'Arriving','','',''),(5,'Mock','','',''),(6,'Twice','','',''),(6,'twice','','','');
        """)
        def refs():
            return re.findall('class="reference">([^<]+)', self.get('view=records&hotel_id=1&flag=duplicate'))
        self.assertEqual(refs(), ['OneSubmission', 'Demo2', 'Demo1'])
        self.db.executescript("update bookings set deleted_at='gone' where id=2;update guests set name=' ' where booking_id=6;")
        self.assertEqual(refs(), [])

    def test_duplicate_filter_prunes_before_effective_date_comparisons(self):
        # Count calls rather than wall time: unrelated stays must not cause a quadratic scan.
        self.db.executescript("""
            with recursive n(i) as (select 1 union all select i+1 from n where i<500)
            insert into bookings(id,reference,hotel_id,arrival,departure,guest_count,created_at)
            select i,'Sample'||i,1,date('2025-01-01','+'||i||' days')||'T16:00',
                   date('2025-01-02','+'||i||' days')||'T11:00',1,'' from n;
            insert into guests(booking_id,name,nationality,address,contact)
            select id,case when id<250 then 'Same' else reference end,'','','' from bookings;
        """)
        checks = int(self.php("""require 'app.php';
            $sql='SELECT count(*) FROM '.roster_bookings_sql().' b WHERE b.hotel_id=:hotel AND b.deleted_at IS NULL AND '.desk_flag_sql('duplicate');
            $calls=0;
            $db->createFunction('stay_time',static function($i,$a,$b,$x,$y)use(&$calls){++$calls;return $i?$b:$a;},5,SQLITE3_DETERMINISTIC);
            rows($sql,['hotel'=>1]);echo $calls;"""))
        self.assertLess(checks, 10000)

    def test_cancelled_or_mixed_stays_warn_in_cards_and_roster_without_hiding_guests(self):
        self.linked()
        self.db.executescript("update invitations set status='cancelled' where id=1;")
        for code, cancelled, split in [('zh', '订单取消，核实是否入住', '同团日期不同'),
                                       ('ja', '予約キャンセル', '同じグループで宿泊日が異なります'),
                                       ('en', 'Reservation cancelled', 'Different stay dates in this group')]:
            cards = self.get('view=records&lang=' + code + '&hotel_id=1')
            self.assertEqual(cards.count(cancelled), 2)
            self.assertEqual(cards.count(split), 2)
            preview = self.roster('lang=' + code + '&hotel_id=1&start=2025-01-09&end=2025-01-09')
            controls = preview.split('class="card roster-sheet"', 1)[0]
            self.assertIn(cancelled, controls)
            self.assertIn(split, controls)
            self.assertIn('Demo1', preview)
            self.assertNotIn('Demo2', preview)
            self.assertNotIn('ORDER', preview)
            self.assertNotIn('SecretToken', preview)
            self.assertIn('予約キャンセル', preview.split('<tbody>')[1])
            self.assertNotIn(cancelled, self.get('view=records&hotel_id=2'))
        self.db.executescript("""
            update invitations set status='active' where id=1;
            update bookings set actual_arrival='2025-01-09T18:00',actual_departure='2025-01-11T08:00' where id=2;
        """)
        same = self.get('view=records&hotel_id=1&lang=en')
        self.assertNotIn('Different stay dates', same)
        self.assertNotIn('Reservation cancelled', same)
        self.db.executescript("update bookings set actual_arrival='',actual_departure='',deleted_at='gone' where id=2;")
        self.assertNotIn('Different stay dates', self.get('view=records&hotel_id=1&lang=en'))

    def test_csv_rejects_invalid_ranges_instead_of_downloading(self):
        self.stays()
        invalid = ['date=2025-01-10&end=2025-01-09', 'date=2025-02-29', 'date=2025-01-01-extra',
                   'end=2025-01-12', 'date[]=2025-01-10', 'date=0000-01-01', 'date=%00']
        for params in invalid:
            body = self.get('view=records&lang=en&export=1&' + params)
            self.assertTrue('Check the date range.' in body and 'Demo1' not in body and not body.startswith('\ufeff'), params)
        self.assertEqual(self.db.execute("select outcome from admin_audit where action='records_csv'").fetchall(),
                         [('rejected',)] * len(invalid))
        csv = self.get('view=records&date=2025-01-10&export=1')
        self.assertTrue(csv.startswith('\ufeff') and 'Demo2' in csv and 'Demo1' not in csv)
        self.assertEqual(self.db.execute('select outcome from admin_audit order by id desc limit 1').fetchone(), ('ok',))

    def test_restore_instructions_and_confirmation_follow_admin_language(self):
        for lang, instructions, confirm in [('en', 'Choose a ZIP backup', 'Overwrite the current data'),
                                           ('zh', '选择新版 ZIP 备份', '确认使用此备份'),
                                           ('ja', 'ZIPバックアップを選択', '上書きしますか')]:
            page = self.get('view=backup&lang=' + lang)
            self.assertTrue(instructions in page and confirm in page, lang)
            if lang == 'en':
                self.assertNotIn('选择新版', page)
                self.assertNotIn('确认使用此备份', page)

    def test_backup_notices_use_calendar_period_and_are_silent_when_off(self):
        self.db.executescript("""
            insert into settings values ('auto_backup_schedule','off'),('auto_backup_error','2024-01-01T11:00:00+09:00'),
                ('auto_backup_last_time','2024-01-01T02:00:00+09:00');
        """)
        disabled = self.get('view=backup&lang=en')
        self.assertFalse('Automatic backup failed' in disabled or 'overdue' in disabled)
        # An occupied worker lock leaves the last result observable when the admin page opens.
        def panel(lang):
            return self.php("$lock=fopen('private/auto-backup.lock','c');flock($lock,LOCK_EX);"
                            "$_SERVER['REQUEST_METHOD']='GET';$_GET=['view'=>'backup','lang'=>'" + lang +
                            "'];require 'admin.php';").split('data-panel="backup"', 1)[1].split('</section>', 1)[0]
        for schedule, lang, failed, overdue in [('daily', 'en', 'Automatic backup failed', 'overdue'),
                                                 ('weekly', 'ja', '自動バックアップに失敗', '期限を過ぎ'),
                                                 ('monthly', 'zh', '自动备份失败', '逾期')]:
            self.db.execute("update settings set value=? where key='auto_backup_schedule'", (schedule,))
            self.db.execute("update settings set value='failure' where key='auto_backup_error'")
            self.db.execute("update settings set value='2024-01-01T02:00:00+09:00' where key='auto_backup_last_time'")
            self.db.commit()
            self.assertIn(failed, panel(lang))
            self.db.executescript("update settings set value='' where key='auto_backup_error';")
            self.assertIn(overdue, panel(lang))
            self.php("require 'app.php';require 'auto_backup.php';put_setting('auto_backup_last_time',date('c'));")
            self.assertNotIn(overdue, panel(lang))

    def test_roster_rejects_invalid_exports(self):
        self.stays()
        for params in ('start=2025-01-10&end=2025-01-09', 'start=2025-02-29&end=2025-03-01',
                       'start[]=2025-01-10&end=2099-01-01', 'start=0000-01-01&end=2025-12-31'):
            page = self.roster('lang=en&hotel_id=1&format=xlsx&' + params)
            self.assertTrue('Choose valid start and end dates.' in page and 'roster-sheet" lang' not in page, params)
            self.assertEqual(self.db.execute('select action,outcome from admin_audit order by id desc limit 1').fetchone(),
                             ('roster_xlsx', 'rejected'))

    def browser_page(self):
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            address = '127.0.0.1:%d' % sock.getsockname()[1]
        server = subprocess.Popen(['php', '-d', 'session.save_path=' + str(self.site), '-S', address],
                                  cwd=self.site, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, 4)
        self.addCleanup(server.terminate)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', int(address.split(':')[1])), timeout=1):
                    break
            except OSError:
                time.sleep(.02)
        pw = sync_playwright().start()
        self.addCleanup(pw.stop)
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
        self.addCleanup(browser.close)
        self.url = 'http://' + address + '/'
        context = browser.new_context(viewport={'width': 390, 'height': 844})
        context.add_cookies([dict(name='hotel_v3', value='desk', url=self.url)])
        page = context.new_page()
        page.set_default_timeout(4000)
        return page

    @unittest.skipUnless(sync_playwright, 'Requires Chromium and Playwright')
    def test_current_roster_dates_without_search(self):
        self.stays()
        p = self.browser_page()
        p.add_init_script('window.print=()=>window.printed=document.querySelector(".roster-sheet").innerText')
        p.goto(self.url + 'roster_export.php?lang=en&hotel_id=1&start=2025-01-09&end=2025-01-09')
        self.assertIn('Demo1', p.inner_text('.roster-sheet'))
        p.fill('[name=start]', '2025-01-13')
        p.fill('[name=end]', '2025-01-13')
        with p.expect_download() as download:
            p.get_by_text('Download Excel', exact=True).click()
        self.assertIn('2025-01-13-2025-01-13', download.value.suggested_filename)
        with zipfile.ZipFile(download.value.path()) as archive:
            root = ElementTree.fromstring(archive.read('xl/worksheets/sheet1.xml'))
            values = [cell.text for cell in root.findall('.//{*}t')]
            self.assertIn('2025-01-13 ～ 2025-01-13', values)
            self.assertIn('Demo3', values)
            self.assertNotIn('Demo1', values)
        self.assertFalse(p.is_visible('.roster-sheet'))
        p.get_by_text('Print', exact=True).click()
        p.wait_for_function('!!window.printed')
        self.assertIn('2025-01-13 ～ 2025-01-13', p.evaluate('window.printed'))
        self.assertNotIn('Demo1', p.evaluate('window.printed'))
        p.fill('[name=end]', '2025-01-12')
        p.get_by_text('Print', exact=True).click()
        self.assertIsNone(p.evaluate('window.printed'))
        self.assertIn('Choose valid start and end dates.', p.inner_text('body'))

    def test_return_to_roster_across_hotel_switch_and_after_save(self):
        self.stays()
        roster = self.roster('hotel_id=1&start=2025-01-09&end=2025-01-09&lang=en')
        edit_url = unescape(re.search('href="(admin.php\\?view=edit[^"]+)"', roster)[1])
        self.assertIn('hotel_id=1', edit_url)
        self.get('view=records&hotel_id=2')
        query = urlsplit(edit_url).query
        self.assertIn('Demo1', self.get(query))
        page = self.get(query, dict(action='edit', csrf='demo', hotel_id='1', id='1', room='A',
                                    arrival='2025-01-09T16:00', departure='2025-01-11T11:00',
                                    guest_count='1', guests={'1': {'name': 'Leaving'}}))
        self.assertEqual(self.db.execute('select room from bookings where id=1').fetchone(), ('A',))
        result = re.search('href="(roster_export.php\\?[^\"]+)">Back to guest register', page)
        self.assertIsNotNone(result)
        target = urlsplit(unescape(result[1]))
        self.assertIn('hotel_id=1', target.query)
        self.assertTrue(target.fragment)
        restored = self.roster(target.query)
        self.assertIn('2025-01-09 ～ 2025-01-09', restored)
        self.assertIn('id="' + target.fragment + '"', restored)
        self.assertNotIn('Demo2', restored)
        mismatch = self.get(query.replace('hotel_id=1', 'hotel_id=2') + '&return=https://other.invalid/')
        self.assertTrue('Registration not found for this hotel.' in mismatch and 'Demo1' not in mismatch)
        self.assertNotIn('href="https://other.invalid', mismatch)
        self.assertNotIn('>Back to guest register', mismatch)

    def test_add_never_edits_existing_hotel(self):
        self.allow_rejection=True
        before=self.db.execute('SELECT * FROM hotels ORDER BY id').fetchall()
        self.get('view=hotels',dict(action='add_hotel',csrf='demo',id=1,name='Wrong',slug='new'))
        self.get('view=hotels',dict(action='save_hotel',csrf='demo',name='Wrong',slug='new'))
        self.assertEqual(self.db.execute('SELECT * FROM hotels ORDER BY id').fetchall(),before)

    def test_default_room_is_optional_per_hotel_and_never_rewrites_existing_stays(self):
        self.stays()
        page = self.get('view=hotels&lang=en')
        self.assertEqual(page.count('name="default_room"'), 3)
        self.assertIn('Default room', page)
        self.get('view=hotels', dict(action='add_hotel', csrf='demo', name='Third', slug='third', default_room='001'))
        self.get('view=hotels', dict(action='save_hotel', csrf='demo', id=1, name='Demo', default_room=' A & B '))
        self.assertEqual(self.db.execute("select key,value from settings where key like 'default_room_%' order by key").fetchall(),
                         [('default_room_1', 'A & B'), ('default_room_3', '001')])
        self.assertIn('value="A &amp; B"', self.get('view=hotels'))
        self.allow_rejection = True
        self.get('view=hotels', dict(action='save_hotel', csrf='demo', id=1, name='Wrong', default_room='x' * 101))
        self.assertEqual(self.db.execute('select name from hotels where id=1').fetchone(), ('Demo',))
        self.assertEqual(self.db.execute("select value from settings where key='default_room_1'").fetchone(), ('A & B',))
        self.assertEqual(self.db.execute("select distinct room from bookings").fetchall(), [('',)])
        self.get('view=hotels', dict(action='delete_hotel', csrf='demo', id=3))
        self.assertIsNone(self.db.execute("select value from settings where key='default_room_3'").fetchone())

    @unittest.skipUnless(sync_playwright, 'Requires Chromium and Playwright')
    def test_missing_room_fallback_requires_explicit_confirmed_hotel_default(self):
        self.stays()
        self.db.executescript("""
            update guests set sex='other',age=31,passport_mode='domestic',previous_place='A',next_place='B';
            update bookings set room='203' where id=2;
            update bookings set hotel_id=2 where id=3;
            insert into settings values('default_room_1','001'),('default_room_2','302');
        """)
        self.assertIn('Demo1', self.get('view=records&hotel_id=1&flag=missing'))
        self.assertNotIn('Demo1', self.get('view=records&hotel_id=1&flag=ready'))
        p = self.browser_page()
        p.goto(self.url + 'roster_export.php?start=2025-01-09&end=2025-01-13&hotel_id=1&lang=en')
        self.assertIn('要確認：室名', p.inner_text('.roster-sheet'))
        self.assertNotIn('001', p.inner_text('.roster-sheet'))
        p.check('[name=use_default_room]')
        p.wait_for_selector('.roster-sheet')
        self.assertEqual(p.locator('tbody td:nth-child(12)').all_inner_texts(), ['001', '203'])
        self.assertNotIn('要確認：室名', p.inner_text('.roster-sheet'))
        p.locator('.edit-cell a').first.click()
        p.get_by_text('Back to guest register', exact=True).click()
        self.assertTrue(p.is_checked('[name=use_default_room]'))
        with p.expect_download() as download:
            p.get_by_text('Download Excel', exact=True).click()
        with zipfile.ZipFile(download.value.path()) as archive:
            root = ElementTree.fromstring(archive.read('xl/worksheets/sheet1.xml'))
            self.assertEqual([root.find('.//{*}c[@r="L%d"]/{*}is/{*}t' % r).text for r in (6, 7)], ['001', '203'])
        self.assertEqual(self.db.execute('select room from bookings where id=1').fetchone(), ('',))
        p.select_option('[name=hotel_id]', '2')
        p.wait_for_selector('td:text("Demo3")')
        self.assertFalse(p.is_checked('[name=use_default_room]'))
        self.assertIn('要確認：室名', p.inner_text('.roster-sheet'))
        self.assertNotIn('302', p.inner_text('.roster-sheet'))

    @unittest.skipUnless(sync_playwright, 'Requires Chromium and Playwright')
    def test_filter_and_page_round_trip_without_sharing_search_text(self):
        for i in range(1, 21):
            self.db.execute("insert into bookings(id,reference,hotel_id,arrival,departure,guest_count,created_at) "
                            "values (?,?,1,'2025-01-09T16:00','2025-01-11T11:00',1,'')", (i, 'Ref' + str(i)))
            self.db.execute("insert into guests(booking_id,name,nationality,address,contact) "
                            "values (?,'Confidential','Japan','A','B')", (i,))
        self.db.commit()
        p = self.browser_page()
        p.goto(self.url + 'admin.php?view=records&hotel_id=1&lang=en')
        p.fill('[name=q]', 'Confidential')
        p.fill('[name=date]', '2025-01-10')
        p.click('.filter-more summary')
        p.fill('[name=end]', '2025-01-12')
        for name, value in [('mode', 'related'), ('flag', 'missing'), ('sort', 'arrival')]:
            p.select_option('[name=' + name + ']', value)
        p.get_by_role('button', name='Search', exact=True).click()
        self.assertNotIn('Confidential', p.url)
        self.assertFalse(any('Confidential' in h for h in p.locator('a').evaluate_all('a=>a.map(x=>x.href)')))
        p.click('.pagination a')
        p.locator('article.record a[href*="view=edit"]').nth(6).click()
        self.assertNotIn('Confidential', p.url)
        p.fill('[name=room]', '101')
        p.locator('form:has([name=room]) button').click()
        p.get_by_text('Back to filtered results', exact=True).click()
        self.assertNotIn('Confidential', p.url)
        self.assertIn('2 / 2', p.inner_text('.pagination'))
        for name, value in [('date', '2025-01-10'), ('end', '2025-01-12'), ('mode', 'related'),
                            ('flag', 'missing'), ('sort', 'arrival'), ('q', 'Confidential')]:
            self.assertEqual(p.input_value('[name=' + name + ']'), value)
        self.assertTrue(p.evaluate('window.scrollY > 0'))
        self.assertIn('101', p.locator('article.record').nth(6).inner_text())
        self.assertNotIn('Confidential', str(self.db.execute('select * from admin_audit').fetchall()))
        saved = p.url
        p.goto(saved.replace('hotel_id=1', 'hotel_id=2'))
        self.assertNotIn('Confidential', p.content())
        p.context.clear_cookies()
        p.goto(saved)
        self.assertNotIn('Confidential', p.content())
