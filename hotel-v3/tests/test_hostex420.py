"""Hostex reconciliation: local PHP worker, loopback forms and synthetic stays only."""
import json
import re
import subprocess
import unittest
from datetime import datetime, time, timedelta, timezone
from urllib.error import HTTPError
from urllib.request import urlopen

import test_guest
import test_progress_sync

JST = timezone(timedelta(hours=9))


class HostexReconciliation(unittest.TestCase):
    def setUp(self):
        self.site = test_progress_sync.Progress()
        self.addCleanup(self.site.doCleanups)
        self.site.setUp()
        self.db = self.site.db
        self.today = datetime.now(JST).date()

    def change(self, **fields):
        self.site.remote.write_text(json.dumps(dict(self.site.order(), **fields)))

    def legacy(self):
        self.change(check_in_date=str(self.today - timedelta(days=3)),
                    check_out_date=str(self.today + timedelta(days=2)))
        self.site.worker()
        if 'party_mode' in {r[1] for r in self.db.execute('PRAGMA table_info(invitations)')}:
            self.db.executescript('UPDATE invitations SET party_mode=0;')
        token = self.db.execute('SELECT token FROM invitations').fetchone()[0]
        self.url = self.site.url + 'index.php?lang=en&r=' + token
        self.site.book(2)
        with urlopen(self.url, timeout=3) as page:
            fields = dict(re.findall(r'name="(reference|form_issued_at|form_signature|r)" value="([a-zA-Z0-9_-]+)"',
                                     page.read().decode()))
        self.assertEqual(set(fields), {'reference', 'form_issued_at', 'form_signature', 'r'})
        self.stale = dict(self.site.data, **fields, hotel='two')

    def test_early_checkout_scan_invalidates_open_and_new_forms(self):
        self.legacy()
        yesterday = self.today - timedelta(days=1)
        self.change(check_out_date=str(yesterday))
        self.site.log.unlink()
        status = self.site.scan()
        self.assertEqual((status['pending'], status['failed']), (0, 0))
        self.assertEqual(self.db.execute('SELECT departure, expires_at, revision FROM invitations').fetchone(),
                         (str(yesterday), int(datetime.combine(yesterday, time(11), JST).timestamp()), 2))
        self.assertIsNone(self.site.order()['custom_fields']['registration_link'])
        self.assertEqual(json.loads(self.site.log.read_text())[2], {'custom_fields': {'registration_link': None}})
        with self.assertRaises(HTTPError) as error:
            urlopen(self.url, timeout=3)
        self.assertEqual(error.exception.code, 410)
        error.exception.close()
        self.assertEqual(self.site.post(self.stale, test_guest.PDF)[0], 410)
        self.assertEqual(self.db.execute('SELECT guest_count FROM bookings').fetchall(), [(2,)])

    def test_checkout_cutoff_job_at_1100_jst(self):
        self.legacy()
        self.change(check_out_date=str(self.today))
        cutoff = int(datetime.combine(self.today, time(11), JST).timestamp())
        q = self.site.queue()
        q.executescript("INSERT INTO jobs(stay,reservation,due) VALUES('S','R',0);")
        (self.site.root / 'clock.php').write_text(f'<?php function time() {{ return {cutoff}; }}')
        result = subprocess.check_output(['php', '-d', 'disable_functions=time', '-d',
                                          'auto_prepend_file=clock.php', 'hostex_worker.php'], cwd=self.site.root)
        self.assertEqual(json.loads(result)['pending'], 0)
        self.assertEqual(self.db.execute('SELECT expires_at, revision FROM invitations').fetchone(), (cutoff, 2))
        self.assertIsNone(self.site.order()['custom_fields']['registration_link'])

    def test_legacy_shrink_below_receipts_blocks_stale_form_and_preserves_everyone(self):
        self.legacy()
        self.site.flags.write_text('{"progress":true,"tags":true}')
        self.change(number_of_guests=1,tags=['VIP','部分登记','未登记','登记完成'])
        status = self.site.scan()
        self.assertEqual(self.db.execute('SELECT guest_count, revision FROM invitations').fetchone(), (1, 2))
        self.assertEqual((status['pending'], status['failed']), (0, 0))
        self.assertFalse(self.site.post(self.stale, test_guest.PDF)[1]['ok'])
        with urlopen(self.url, timeout=3) as page:
            self.assertNotIn('id="registration"', page.read().decode())
        fields = self.site.order()['custom_fields']
        self.assertEqual(self.site.order()['tags'], ['VIP','人数待核对'])
        self.assertEqual(fields['registration_progress'], '2/1')
        self.assertEqual(fields['registration_status'], 'partial')
        self.assertEqual(fields['registration_remaining'], '0')
        self.change(number_of_guests=2)
        self.site.scan()
        self.assertEqual(self.site.order()['custom_fields']['registration_progress'], '2/2')
        self.assertEqual(self.site.order()['tags'], ['VIP','登记完成'])
        self.change(number_of_guests=3)
        self.site.scan()
        self.assertEqual(self.site.order()['tags'], ['VIP','部分登记'])
        with urlopen(self.url, timeout=3) as page:
            self.assertIn('id="registration"', page.read().decode())
        self.assertEqual(self.db.execute('SELECT guest_count FROM bookings').fetchall(), [(2,)])

    def test_mode_selected_at_issue_never_reclassified_on_order_changes(self):
        for count, expected in ((1, 1), (10, 1), (11, 0)):
            with self.subTest(count=count):
                self.change(stay_code=f'S{count}', reservation_code=f'R{count}', number_of_guests=count,
                            custom_fields={'registration_link': 'https://site.invalid/?r=stale12345678901'})
                self.site.worker() if count == 1 else self.site.scan()
                sql = 'SELECT token, party_mode FROM invitations WHERE order_id=?'
                token, mode = self.db.execute(sql, (f'S{count}',)).fetchone()
                self.assertEqual(mode, expected)
                self.assertEqual(self.site.order()['custom_fields']['registration_link'],
                                 'https://site.invalid/?r=' + token)
                self.change(number_of_guests=12 if expected else 2)
                self.site.scan()
                self.assertEqual(self.db.execute(sql, (f'S{count}',)).fetchone(), (token, expected))

    def test_reissue_without_progress_survives_worker_retry_and_stale_list(self):
        self.site.flags.write_text('{"progress":false}')
        self.site.worker()
        self.site.log.unlink()
        q = self.site.queue()
        q.executescript('UPDATE scan SET due=9999999999; UPDATE near_scan SET due=9999999999;')
        self.db.executescript("""BEGIN;
            UPDATE invitations SET token='newtoken12345678', revision=revision+1;
            INSERT OR REPLACE INTO hostex_dirty SELECT id,7 FROM invitations;
            COMMIT;""")
        (self.site.root / 'ignore-PATCH').touch()
        status = self.site.worker()
        self.assertEqual((status['pending'], status['last_error']), (1, 'hostex_verify'))
        self.assertEqual(self.db.execute('SELECT * FROM hostex_dirty').fetchall(), [])
        self.assertEqual(json.loads(self.site.log.read_text())[2], {
            'custom_fields': {'registration_link': 'https://site.invalid/?r=newtoken12345678'}})
        (self.site.root / 'ignore-PATCH').unlink()
        q.executescript('UPDATE jobs SET due=0;')
        self.assertEqual(self.site.worker()['pending'], 0)
        self.assertEqual(self.site.order()['custom_fields'], {
            'registration_link': 'https://site.invalid/?r=newtoken12345678', 'other': 'keep'})
        # A restored invitation can have a new token but no dirty marker.
        self.db.executescript("UPDATE invitations SET token='restored12345678', revision=revision+1;")
        self.site.log.unlink()
        self.assertEqual(self.site.scan()['pending'], 0)
        self.assertEqual(json.loads(self.site.log.read_text())[2], {
            'custom_fields': {'registration_link': 'https://site.invalid/?r=restored12345678'}})

    def test_party_writeback_contract_independent_of_order_size(self):
        # Synthetic projections isolate the connector from party form storage.
        result = subprocess.check_output(['php', '-r', """
            require 'hostex_sync.php';
            function invitation_progress(int $id): int { return $id; }
            function party_progress_total(int $id,int $original): int { return $id ?: $original; }
            function rows($sql,$args) { return [['party_mode'=>1]]; }
            foreach ([0,4,5,6] as $n) $out[]=hx_progress_fields($n,5);
            echo json_encode($out);
        """], cwd=self.site.root)
        self.assertEqual(json.loads(result), [
            dict(registration_status='pending', registration_progress='0/5', registration_remaining='5'),
            *[dict(registration_status='complete', registration_progress=f'{n}/{n}', registration_remaining='0')
              for n in (4, 5, 6)]])
