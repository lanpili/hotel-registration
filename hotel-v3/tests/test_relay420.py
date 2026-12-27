"""Synthetic Hostex projections. No external API, real account or guest messages."""
import importlib.util
import json
import sys
import tempfile
import unittest
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path
from unittest.mock import Mock, patch

import test_relay_client

r = test_relay_client.r
EVENT = dict(id=1, type='reservation_updated', timestamp=1000, reservation_code='R-1', stay_code='S:1')


def projection(n, total=3, ordered=3, **changes):
    row = dict(property_id=42, reservation_code='R-1', stay_code='S:1',
               status='accepted', check_in_date='2099-01-01', check_out_date='2099-01-03',
               registration_link='https://site.invalid/hotel/?r=example123456789',
               channel_type='hostex_direct', channel_id='ORDER', conversation_id='demo.42',
               guest_name='Synthetic', number_of_guests=ordered,
               registration_status='pending' if n == 0 else 'complete' if n == total else 'partial',
               registration_progress=f'{n}/{total}', registration_remaining=str(total - n))
    return {**row, **changes}


class RelayFixture(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.queue = r.Queue(self.home)
        self.review = Mock(return_value=True)

    def compare(self, idx, row, *, corroborated=None, **kwargs):
        if corroborated is not None:
            row = (row, corroborated)
        self.queue.store([dict(EVENT, id=idx)])
        return self.queue.compare_registration(idx, row, self.review, **kwargs)


class RelayCorrections(RelayFixture):
    def test_verified_rollback_and_recovery_keep_peak_and_reviews(self):
        for idx, n in enumerate((0, 1, 3), 1):
            self.assertTrue(self.compare(idx, projection(n)))
        self.assertEqual(self.review.call_count, 2)
        self.assertFalse(self.compare(4, projection(0)))
        self.queue = r.Queue(self.home)
        self.assertTrue(self.compare(4, projection(0), corroborated=projection(0)))
        self.assertEqual(self.queue.pending(), [])
        with closing(self.queue.connect()) as db:
            self.assertEqual(db.execute('SELECT counts,peak,complete FROM registration '
                                        'JOIN registration_history USING(property_id,stay)').fetchall(), [('0/3', 3, 0)])
            self.assertEqual(db.execute('SELECT event_id FROM registration_reviews ORDER BY 1').fetchall(), [(2,), (3,)])
        self.queue = r.Queue(self.home)
        self.assertTrue(self.compare(5, projection(3), corroborated=projection(3)))
        self.assertEqual(self.review.call_count, 2)
        self.assertEqual(self.queue.pending(), [])
        with closing(self.queue.connect()) as db:
            self.assertEqual(db.execute('SELECT counts,peak,complete FROM registration '
                                        'JOIN registration_history USING(property_id,stay)').fetchall(), [('3/3', 3, 1)])
            self.assertEqual(db.execute('SELECT event_id FROM registration_reviews ORDER BY 1').fetchall(), [(2,), (3,)])
        self.assertNotIn(b'example123456789', self.queue.path.read_bytes())
        self.assertNotIn(b'Synthetic', self.queue.path.read_bytes())

    def test_disputed_correction_stays_pending(self):
        self.assertTrue(self.compare(1, projection(3)))
        for changes in ({'check_in_date': '2099-01-02'}, {'check_out_date': '2099-01-04'},
                        {'number_of_guests': 4}, {'status': 'cancelled'}, {'guest_name': 'Other'},
                        {'registration_link': 'https://other.invalid/?r=example123456789'},
                        {'registration_link': ''}, {'registration_remaining': '0'}):
            with self.subTest(fields=tuple(changes)):
                bad = projection(0, **changes)
                self.assertFalse(self.compare(2, bad, corroborated=dict(bad)))
        self.assertFalse(self.compare(2, projection(0), corroborated=projection(1)))
        self.assertEqual([e['id'] for e in self.queue.pending()], [2])
        self.review.assert_not_called()

    def test_final_overage_only_schedules_one_count_check_not_a_reply(self):
        current = projection(6, 6, 5)
        self.assertTrue(self.compare(1, projection(0, 5, 5)))
        self.assertFalse(self.compare(2, current))  # A single read is not evidence.
        ask = Mock(side_effect=[None, True])
        for success in (False, True):
            self.assertIs(self.compare(2, current, corroborated=dict(current), confirm_total=ask), success)
        ask.assert_called_with(2, 42, 'R-1', 'S:1', 5, 6)
        self.queue = r.Queue(self.home)
        self.assertTrue(self.compare(3, projection(0, 5, 5), corroborated=projection(0, 5, 5), confirm_total=ask))
        self.assertTrue(self.compare(4, current, corroborated=dict(current), confirm_total=ask))
        self.assertEqual(ask.call_count, 2)
        self.review.assert_not_called()
        with closing(self.queue.connect()) as db:
            self.assertEqual(db.execute('SELECT event_id,purpose,target FROM registration_reviews').fetchall(),
                             [(2, 'cnt:', 6)])

    def test_smaller_group_draft_and_order_only_changes(self):
        self.assertTrue(self.compare(1, projection(0, 5, 5)))
        ask = Mock(return_value=True)
        draft = projection(0, 5, 5)
        self.assertFalse(self.compare(2, draft, now=1000))
        self.assertTrue(self.compare(2, draft, now=1060))
        final = projection(4, 4, 5)
        self.assertFalse(self.compare(3, final, corroborated=dict(final)))  # missing AI consumer
        self.assertTrue(self.compare(3, final, corroborated=dict(final), confirm_total=ask))
        ask.assert_called_once_with(3, 42, 'R-1', 'S:1', 5, 4)
        for idx, count in enumerate((4, 3), start=4):
            order = projection(4, 4, count)
            self.assertFalse(self.compare(idx, order, corroborated=dict(order), confirm_total=ask, now=1100))
            self.assertTrue(self.compare(idx, order, corroborated=dict(order), confirm_total=ask, now=1160))
        self.assertEqual(ask.call_count, 1)
        self.review.assert_not_called()


class HeadcountAdapter(RelayFixture):
    def setUp(self):
        super().setUp()
        self.https = patch('http.client.HTTPSConnection').start()
        self.addCleanup(patch.stopall)
        path = test_relay_client.SCRIPT.with_name('hostex_headcount.py')
        self.assertTrue(path.is_file(), 'Opt-in adapter missing from the example')
        spec = importlib.util.spec_from_file_location('hostex_headcount', path)
        self.module = importlib.util.module_from_spec(spec)
        with patch.dict(sys.modules, relay_client=r):
            spec.loader.exec_module(self.module)
        self.adapter = self.module.HostexHeadcount(self.queue, 'fixture')

    def responses(self, *data):
        def reply(body):
            if isinstance(body, Exception):
                return body
            response = Mock(status=200)
            doc = dict(error_code=200) if body is None else dict(error_code=200, data=body)
            response.read.return_value = json.dumps(doc).encode()
            return response
        self.https.return_value.getresponse.side_effect = [reply(body) for body in data]

    def pair(self, row):
        fields = {k: v for k, v in row.items() if k.startswith('registration_')}
        order = {k: v for k, v in row.items() if k not in fields}
        order.update(custom_fields=dict(fields), rates={'currency': 'JPY', 'amount': 100})
        return dict(reservations=[order], total=1), dict(custom_fields=fields)

    def test_pair_reads_exact_stay_and_independent_fields_no_redirects(self):
        row = projection(6, 6, 5)
        self.responses(*self.pair(row))
        self.assertEqual(self.adapter.read('R-1', 'S:1', 42), (row, row))
        self.https.assert_called_with('api.hostex.io', timeout=10)
        calls = self.https.return_value.request.call_args_list
        self.assertEqual([c.args for c in calls], [('GET', '/v3/reservations?reservation_code=R-1&limit=100'),
                                                   ('GET', '/v3/reservations/S%3A1/custom_fields')])
        for call in calls:
            self.assertEqual(call.kwargs['headers']['Hostex-Access-Token'], 'fixture')
        for invalid in ('S/1', '..', '', 'S%3A1'):
            with self.assertRaises(self.module.Hold):
                self.adapter.read('R-1', invalid, 42)
        self.assertEqual(self.https.return_value.request.call_count, 2)
        for status in (302, 403, 429):
            self.https.return_value.getresponse.side_effect = [Mock(status=status)]
            with self.assertRaises(self.module.Hold):
                self.adapter.read('R-1', 'S:1', 42)

    def test_ambiguous_or_lagged_read_refused(self):
        good, fields = self.pair(projection(6, 6, 5))
        for data in (dict(reservations=good['reservations'] * 2, total=2), dict(good, total=101),
                     dict(reservations=[]), self.pair(projection(6, 6, 5, property_id=2))[0],
                     self.pair(projection(6, 6, 5, status='cancelled'))[0],
                     self.pair(projection(0, 5, 5))[0]):
            self.responses(data, fields)
            with self.assertRaises(self.module.Hold):
                self.adapter.read('R-1', 'S:1', 42)

    def prepare_update(self, n=6):
        self.before = projection(n, n, 5)
        self.after = dict(self.before, number_of_guests=n)
        self.assertTrue(self.compare(1, projection(0, 5, 5), now=900))
        self.assertTrue(self.compare(2, self.before, corroborated=dict(self.before), now=1000,
                                     confirm_total=Mock(return_value=True)))
        self.proof = dict(locked=True, names=['Synthetic'] + [f'Traveller {i}' for i in range(1,n)], reservation_code='R-1', stay_code='S:1', property_id=42, conversation_id='demo.42',
                          question_id='m1', question_at=1010, question_verified=True, message_id='m2',
                          timestamp=1100, number_of_guests=n, sender='guest', latest=True,
                          explicit=True, includes_children=True, final_verified=True)
        self.confirm = Mock(return_value=self.proof)
        self.synced = Mock(return_value=True)
        self.args = dict(human_authorized=True, confirm_guest=self.confirm, site_resynced=self.synced)
        self.thread = dict(id='demo.42', channel_type='hostex_direct', guest={'name': 'Synthetic'},
            activities=[dict(activity_type='reservation', reservation_code='R-1', property={'id': 42},
                             check_in_date='2099-01-01', check_out_date='2099-01-03')],
            messages=[dict(id='m1', sender_role='host', display_type='Text', content='Total including children?',
                           created_at=datetime.fromtimestamp(1010, timezone.utc).isoformat()),
                      dict(id='m2', sender_role='guest', display_type='Text', content=f'{n} including children.',
                           created_at=datetime.fromtimestamp(1100, timezone.utc).isoformat())])
        self.assertTrue(callable(getattr(self.adapter, 'update', None)), 'Missing gated update interface')
        self.writer = self.module.HostexHeadcount(self.queue, 'fixture', enabled=True,
                                                  hostex_only_channels={'hostex_direct'})
        patch('time.time', return_value=1150).start()


    def test_many_properties_isolated(self):
        ids = [42, 76, 905, 12345, 99123456]
        for pid in ids:
            self.queue.schedule_stay(pid,'R-1','S:1','luggage',111)
        self.queue.store([EVENT]); self.responses(dict(reservations=[projection(0,property_id=905,status='cancelled')]))
        self.adapter.route_order(EVENT,905,None,None,None)
        self.assertEqual({k for k,_,_ in self.queue.due_stays(200)},
                         {self.queue.stay_key(p,'R-1','S:1') for p in ids if p!=905})

    def test_per_property_hours(self):
        hours={42:('14:30','10:30'),905:('17:00','09:30')}
        for lang in ('zh','tw','ja','en','ko'):
            s=self.module.cancelled_draft('hours',lang,property_id=905,hours=hours)
            self.assertIn('17:00',s);self.assertIn('09:30',s);self.assertNotIn('14:30',s)
        with self.assertRaises(self.module.Hold):self.module.cancelled_draft('hours','en',property_id=99,hours=hours)
        with self.assertRaises(self.module.Hold):self.module.cancelled_draft('hours','ja')

    def test_stay_tasks_cancel_only_exact_stay(self):
        q=self.queue
        for k in ('luggage','lock_window','registration_reminder','completion','headcount'):
            self.assertTrue(q.schedule_stay(42,'R-1','S:1',k,1200))
        self.assertTrue(q.schedule_stay(42,'R-1','S:2','luggage',1200))
        with self.assertRaises(ValueError):q.schedule_stay(42,'R-1','S:1','guest_chat',1200)
        self.queue.store([EVENT]); self.responses(dict(reservations=[projection(0,status='cancelled')]))
        retire=Mock(side_effect=[False,True])
        self.assertFalse(self.adapter.route_order(EVENT,42,None,None,None,retire_stay=retire))
        self.assertEqual(len(q.due_stays(1300)),1)
        self.assertFalse(q.schedule_stay(42,'R-1','S:1','completion',1400))
        self.responses(dict(reservations=[projection(0,status='cancelled')]))
        self.assertTrue(self.adapter.route_order(EVENT,42,None,None,None,retire_stay=retire))
        self.assertEqual(len(r.Queue(self.home).due_stays(1500)),1)
        retire.assert_called_with(42,'R-1','S:1')

    def test_unconfirmed_keeps_tasks(self):
        self.queue.schedule_stay(42,'R-1','S:1','lock_window',1000)
        self.queue.store([EVENT]); self.responses(dict(reservations=[projection(0,status='pending')]))
        retire=Mock();self.adapter.route_order(EVENT,42,None,None,self.review,retire_stay=retire)
        retire.assert_not_called();self.assertEqual(len(self.queue.due_stays(1200)),1)

    def test_prebooking_inquiry(self):
        self.prepare_update(3)
        self.thread['activities'][0]['activity_type']='inquiry'
        e=dict(type='message_created',conversation_id='demo.42',message_id='m2',id=3,timestamp=1100)
        self.queue.store([e]);self.responses(self.thread)
        self.assertTrue(self.adapter.route_message(e,42,self.review))
        self.review.assert_called_once_with('demo.42','m2','inquiry')

    def test_vacancy_evidence(self):
        dates=['2099-01-01','2099-01-02','2099-01-03']
        rules=dict(closed_on_arrival=False,closed_on_departure=False,min_stay_on_arrival=1,max_stay_on_arrival=10)
        rows=[dict(date=x,available=True,inventory=1,restrictions=rules) for x in dates]
        rows[-1].update(available=False,inventory=0)
        def api(path,body=None,**kw):
            link=dict(channel_type='airbnb',listing_id='abc')
            return {'properties':[dict(id=42,channels=[link],availabilities=rows)],'reservations':[],
                    'listings':[dict(link,shelf_status='on',calendar=rows)]}
        args=(api,42,'airbnb','abc',dates[0],dates[-1])
        self.assertTrue(self.module.window_check(*args)[0])
        rules['closed_on_departure']=True
        with self.assertRaises(self.module.Hold):self.module.window_check(*args)
        rules['closed_on_departure']=False;rows[1]['inventory']=0
        with self.assertRaises(self.module.Hold):self.module.window_check(*args)
        rows[1]['available']=False;self.assertFalse(self.module.window_check(*args)[0])
        rows.pop(1)
        with self.assertRaises(self.module.Hold):self.module.window_check(*args)

    def test_cancel_silent_no_fields(self):
        self.queue.store([EVENT])
        row = projection(0, status='cancelled', custom_fields=None)
        self.responses(dict(reservations=[row]))
        self.assertTrue(self.adapter.route_order(EVENT,42,self.review,self.review,self.review))
        self.review.assert_not_called()
        self.assertEqual(self.queue.pending(),[])
        self.assertEqual(self.https.return_value.request.call_count,1)

    def test_unusual_status_alert_once(self):
        for i in (1,2):
            event=dict(EVENT,id=i)
            self.queue.store([event]); self.responses(dict(reservations=[projection(0,status='pending')]))
            self.assertTrue(self.adapter.route_order(event,42,None,None,self.review))
        self.review.assert_called_once_with(42,'2099-01-01')

    def test_failed_alert_keeps_task(self):
        self.queue.store([EVENT]); self.responses(dict(reservations=[projection(0,status='other')]))
        self.assertFalse(self.adapter.route_order(EVENT,42,None,None,Mock(return_value=False)))
        self.assertEqual(self.queue.pending(),[EVENT])

    def test_active_reads_both_fields(self):
        self.queue.store([EVENT]); self.responses(*self.pair(projection(0)))
        self.assertTrue(self.adapter.route_order(EVENT,42,self.review,self.review,self.review))
        self.review.assert_not_called()
        self.assertEqual(self.https.return_value.request.call_count,2)

    def test_cancelled_chat_and_echo(self):
        self.prepare_update(3)
        event=dict(type='message_created',conversation_id='demo.42',message_id='m2',id=3,timestamp=1100)
        order=dict(self.before,status='cancelled',custom_fields=None,number_of_guests=0)
        self.queue.store([event]); self.responses(self.thread,dict(reservations=[order]))
        self.assertTrue(self.adapter.route_message(event,42,self.review))
        self.review.assert_called_once_with('demo.42','m2','cancelled')
        self.assertTrue(all(c.args[0]=='GET' for c in self.https.return_value.request.call_args_list))
        echo=dict(event,id=4,message_id='m1'); self.queue.store([echo]); self.responses(self.thread)
        self.assertTrue(self.adapter.route_message(echo,42,self.review))
        self.review.assert_called_once()

    def test_cancelled_chat_retry_and_duplicate(self):
        self.prepare_update(3)
        wake = Mock(side_effect=[False, True, True])
        for idx, expected in [(3,False),(3,True),(4,True)]:
            e=dict(type='message_created',conversation_id='demo.42',message_id='m2',id=idx,timestamp=1100)
            self.queue.store([e]);self.responses(self.thread,dict(reservations=[dict(self.before,status='cancelled')]))
            self.assertIs(self.adapter.route_message(e,42,wake),expected)
        self.assertEqual(wake.call_count,2)

    def test_cancellation_disables_pending_review(self):
        self.prepare_update(3)
        e=dict(EVENT,id=3); self.queue.store([e]);self.responses(dict(reservations=[dict(self.before,status='cancelled')]))
        self.assertTrue(self.adapter.route_order(e,42,None,None,None))
        with closing(self.queue.connect()) as db:
            self.assertEqual(db.execute('SELECT peak FROM registration_history').fetchone(),(3,))
            with self.assertRaises(self.module.Hold):self.writer._candidate(db,2,self.before)

    def test_cancelled_chat_mismatch(self):
        self.prepare_update(3)
        event=dict(type='message_created',conversation_id='demo.42',message_id='m2',id=3,timestamp=1100)
        self.queue.store([event]); self.responses(self.thread,dict(reservations=[dict(self.before,status='cancelled',conversation_id='other')]))
        with self.assertRaises(self.module.Hold):self.adapter.route_message(event,42,self.review)
        self.review.assert_not_called()

    def test_closed_topics(self):
        for lang in ('zh','tw','ja','en','ko'):
            for topic in ('hours','rebook','thanks'):
                self.assertTrue(self.module.cancelled_draft(topic,lang,property_id=42,hours={42:('14:00','10:00')}))
        for topic in ('refund','lock','registration','complaint','mixed'):
            with self.assertRaises(self.module.Hold):self.module.cancelled_draft(topic,'zh')

    def test_binding_and_language(self):
        self.assertEqual(r.CLIENT_VERSION, '4.2.7')
        for word in ['实际入住的确是3人','是的，3人','我們實際入住三位','Yes, 3 people','はい、3名です。','네, 3명입니다']:
            self.assertEqual(self.module.number(word), 3, word)
        for word in ['大概3人','3人？','3人另有小孩','3人\n\nUnknown','3 adults','3人或4人']:
            self.assertIsNone(self.module.number(word))

    def test_conflict_before_patch(self):
        self.prepare_update(3)
        for bad in [dict(locked=False),dict(names=['Synthetic','a','A']),dict(names=['a','b','c'])]:
            with self.assertRaises(self.module.Hold):
                self.module.confirmation(self.thread,self.before,dict(self.proof,**bad),1000,3)
        self.thread['messages'][-1]['content']='实际入住的确是4人'
        with self.assertRaises(self.module.Hold):
            self.module.confirmation(self.thread,self.before,self.proof,1000,3)

    def test_verified_same_count_review(self):
        self.prepare_update(3)
        self.responses(self.thread, *self.pair(self.before), None, *self.pair(self.after))
        self.assertEqual(self.writer.update(2,self.before,**self.args),'verified')
        self.queue = r.Queue(self.home)
        self.assertTrue(self.compare(3,self.after,corroborated=dict(self.after),now=1160))
        self.review.assert_called_once_with(3,42,'S:1','3/3','3/3')
        self.compare(4,self.after,corroborated=dict(self.after),now=1170)
        self.assertEqual(self.review.call_count,1)

    def test_headcount_only_update_and_readback(self):
        self.prepare_update()
        self.responses(self.thread, *self.pair(self.before), None, *self.pair(self.after))
        self.assertEqual(self.writer.update(2, self.before, **self.args), 'verified')
        self.confirm.assert_called_once_with(self.thread, self.before)
        self.synced.assert_called_once_with(2, self.after)
        calls = self.https.return_value.request.call_args_list
        self.assertEqual([c.args[0] for c in calls], ['GET', 'GET', 'GET', 'PATCH', 'GET', 'GET'])
        self.assertEqual(calls[0].args[1], '/v3/conversations/demo.42')
        self.assertEqual(calls[3].args[1], '/v3/reservations/S%3A1')
        self.assertEqual(json.loads(calls[3].kwargs['body']), {'number_of_guests': 6})
        self.assertEqual(calls[3].kwargs['headers']['Content-Type'], 'application/json')
        with closing(self.queue.connect()) as db:
            self.assertEqual(db.execute('SELECT state FROM headcount_writes').fetchall(), [('verified',)])
        with self.assertRaises(self.module.Hold):
            self.writer.update(2, self.before, **self.args)
        self.assertEqual(self.https.return_value.request.call_count, 6)

    def test_disabled_no_human_or_unknown_channel_never_touches_transport(self):
        self.prepare_update()
        channels = self.module.HostexHeadcount(self.queue, 'fixture', enabled=True,
                                               hostex_only_channels={'different-channel'})
        for client, allowed in ((self.adapter, True), (channels, True), (self.writer, False), (self.writer, 1)):
            with self.assertRaises(self.module.Hold):
                client.update(2, self.before, **dict(self.args, human_authorized=allowed))
        for bad in (dict(self.before, number_of_guests=4), projection(0, 5, 5), projection(3, 5, 5)):
            with self.assertRaises(self.module.Hold):
                self.writer.update(2, bad, **self.args)
        self.https.assert_not_called()
