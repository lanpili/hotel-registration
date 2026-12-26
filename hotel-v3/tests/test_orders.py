import datetime as dt
import http.client
import json
import re
import pathlib
import shutil
import sqlite3
import stat
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
DAY = '2032-01-10'
END = '2032-01-13'


def stamp(seconds=0):
    return (dt.datetime.now(dt.timezone.utc) + dt.timedelta(seconds=seconds)).isoformat(timespec='seconds')


def order(**values):
    return dict(dict(id='demo-A', check_in=DAY, check_out=END, guest_count=2, guest_name='Demo Chen'), **values)


def snapshot(**values):
    return dict(dict(hotel_id=1, hotel_slug='demo-one', generated_at=stamp(-60), complete=True,
                     **{'from': DAY, 'to': END}, orders=[order()]), **values)


class Orders(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = pathlib.Path(temp.name)
        for f in ROOT.glob('*.php'):
            shutil.copy(f, self.root)
        self.php("require 'app.php';")
        self.db = sqlite3.connect(self.root / 'private/hotel.sqlite')
        self.addCleanup(self.db.close)
        self.db.executemany('INSERT INTO hotels(name,slug,folder_key,created_at) VALUES(?,?,?,?)',
                            [(s, s, s, stamp()) for s in ('demo-one', 'demo-two')])
        self.db.commit()

    def php(self, code):
        r = subprocess.run(['php', '-d', 'session.save_path=.', '-r', code], cwd=self.root, capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertFalse(r.stderr, r.stderr)
        return r.stdout

    def load(self, data, hotel=1, ok=True, file='-'):
        raw = data if isinstance(data, str) else json.dumps(data)
        r = subprocess.run(['php', 'orders_import.php', str(hotel), file], cwd=self.root,
                           input=raw, capture_output=True, text=True)
        self.assertEqual(r.returncode == 0, ok, r.stdout + r.stderr)
        self.assertNotIn('Chen', r.stdout + r.stderr)
        return r

    def summary(self, hotel=1, day=DAY):
        return json.loads(self.php("require 'app.php'; require 'orders.php'; "
                                   f"echo json_encode(orders_summary({hotel},'{day}'));"))

    def test_import_scoped_snapshot(self):
        self.load(snapshot())
        self.assertEqual(self.summary(), dict(missing=1, review=0, matched=0))
        self.assertEqual(self.summary(day=END), dict(missing=0, review=0, matched=0))
        self.assertIsNone(self.summary(day='2032-01-09'))
        self.assertIsNone(self.summary(hotel=2))
        folder = self.root / 'private/orders'
        self.assertEqual(stat.S_IMODE(folder.stat().st_mode), 0o700)
        files = list(folder.iterdir())
        self.assertEqual(len(files), 1)
        self.assertEqual(stat.S_IMODE(files[0].stat().st_mode), 0o600)

    def test_invalid_snapshots_never_replace_previous(self):
        self.load(snapshot())
        bad = ['{', ' ' * (1024 * 1024) + json.dumps(snapshot()), snapshot(complete=False),
               snapshot(hotel_id=2), snapshot(hotel_slug='demo-two'), snapshot(to='2032-02-31'),
               snapshot(to='2034-01-01'), snapshot(generated_at=stamp(-90000)), snapshot(generated_at=stamp(600)),
               snapshot(generated_at='now'), snapshot(orders=[order(), order()]), snapshot(orders={}),
               snapshot(orders=[order(check_in='2032-01-09')]), snapshot(orders=[order(check_out=DAY)]),
               snapshot(orders=[order(guest_name=' ')]), snapshot(orders=[order(guest_count=0)]),
               snapshot(orders=[order(guest_count='1')]), snapshot(orders=[order(id='')]),
               snapshot(orders=[order(status='cancelled')]), snapshot(orders=[order(passport='PRIVATE')])]
        for data in bad:
            self.load(data, ok=False)
        self.load(snapshot(hotel_id=33), hotel=33, ok=False)
        self.assertEqual(self.summary()['missing'], 1)
        self.assertIsNone(self.summary(day='2032-01-11x'))

    def test_cli_file_replaces_not_appends(self):
        self.load(snapshot())
        (self.root / 'clean.json').write_text(json.dumps(snapshot(generated_at=stamp(-10), orders=[])))
        self.load('ignored', file='clean.json')
        self.assertEqual(self.summary()['missing'], 0)

    def test_no_replay_or_implicit_rebind(self):
        first = snapshot(generated_at=stamp(-30))
        self.load(first)
        self.load(first)
        self.load(snapshot(generated_at=stamp(-60), orders=[]), ok=False)
        self.load(dict(first, orders=[]), ok=False)
        self.assertEqual(self.summary()['missing'], 1)
        file, = (self.root / 'private/orders').iterdir()
        original = file.read_bytes()
        file.write_text(json.dumps(dict(first, orders=[])))
        self.assertIsNone(self.summary())
        file.write_bytes(original)
        self.db.execute("DELETE FROM settings WHERE key LIKE 'integration_%'")
        self.db.commit()
        self.assertIsNone(self.summary())
        self.load(snapshot(generated_at=stamp(-1), orders=[]))
        self.assertEqual(self.summary()['missing'], 0)
        self.assertEqual(len(list(file.parent.iterdir())), 1)

    def test_private_directory_symlink_rejected(self):
        (self.root / 'private/orders').symlink_to(self.root, target_is_directory=True)
        self.load(snapshot(), ok=False)
        self.assertIsNone(self.summary())

    def register(self, *names, start=DAY, end=END, hotel=1, declared=None, deleted=None):
        ref = 'test-' + str(self.db.execute('SELECT COUNT(*) FROM bookings').fetchone()[0])
        row = self.db.execute('INSERT INTO bookings(reference,arrival,departure,created_at,guest_count,hotel_id,'
                              'deleted_at) VALUES(?,?,?,?,?,?,?)',
                              (ref, start + 'T16:00', end + 'T10:00', stamp(), declared or len(names), hotel, deleted))
        self.db.executemany('INSERT INTO guests(booking_id,name,nationality,address,contact) VALUES(?,?,?,?,?)',
                            [(row.lastrowid, name, 'Japan', 'PRIVATE', 'PRIVATE') for name in names])
        self.db.commit()
        return ref

    def report(self):
        return json.loads(self.php("require 'app.php'; require 'orders.php'; echo json_encode(orders_report(1));"))

    def test_live_group_match(self):
        self.load(snapshot())
        self.register('Demo Chen', 'Another', hotel=2)
        self.register('Demo Chen', 'Another', deleted=stamp())
        self.assertEqual(self.summary()['missing'], 1)
        ref = self.register('Another', 'CHEN Alex')
        self.assertEqual(self.summary(), dict(matched=1, missing=0, review=0))
        row, = self.report()['rows']
        self.assertEqual(row['references'], [ref])
        self.assertEqual(row['registered'], 2)
        self.assertNotIn('PRIVATE', str(row))

    def test_count_discrepancy_split_and_suspected_duplicate(self):
        self.load(snapshot(orders=[order(guest_name='山田太郎')]))
        self.register('山田 花子')
        self.assertEqual(self.summary()['review'], 1)
        self.assertIn('count', self.report()['rows'][0]['issues'])
        self.register('Example Two')
        self.assertEqual(self.summary()['matched'], 1)
        self.assertEqual(len(self.report()['rows'][0]['references']), 2)
        self.register('  example   TWO ')
        self.assertEqual(self.summary()['review'], 1)
        self.assertIn('duplicate', self.report()['rows'][0]['issues'])

    def test_declared_count_and_name_only_are_not_proof(self):
        self.load(snapshot())
        self.register('Demo Chen', declared=2)
        self.assertEqual(self.summary()['review'], 1)
        self.assertIn('roster', self.report()['rows'][0]['issues'])

    def test_count_alone_does_not_match(self):
        self.load(snapshot())
        self.register('Demolition', 'Cheng')
        self.assertEqual(self.summary()['review'], 1)
        self.assertIn('name', self.report()['rows'][0]['issues'])

    def test_ambiguous_does_not_assign_same_registration_twice(self):
        self.load(snapshot(orders=[order(), order(id='demo-B', guest_name='Other Test')]))
        ref = self.register('Demo Chen', 'Another')
        self.assertEqual(self.summary(), dict(matched=0, review=2, missing=0))
        for row in self.report()['rows']:
            self.assertEqual(row['references'], [ref])
            self.assertIn('ambiguous', row['issues'])
            self.assertIsNone(row['registered'])

    def test_date_error_warns_without_claiming_guest(self):
        self.load(snapshot())
        self.register('Demo Chen', 'Another', start='2031-12-31', end='2032-01-02')
        self.register('Unrelated', start='2032-01-11')
        self.assertEqual(self.summary()['missing'], 1)
        wrong = [self.register('Demo Chen', start='2032-01-09'),
                 self.register('Demo Chen', end='2032-01-14'),
                 self.register('Demo Chen', start='2032-01-11', end='2032-01-14'),
                 self.register('Demo Chen', start='2032-01-12')]
        self.assertEqual(self.summary()['review'], 1)
        row, = self.report()['rows']
        self.assertIn('date', row['issues'])
        self.assertCountEqual(row['date_candidates'], wrong)
        self.assertEqual(row['registered'], 0)

    def test_distinct_stays_with_same_arrival_are_independent(self):
        self.load(snapshot(orders=[order(), order(id='demo-B', guest_name='Other Test', check_out='2032-01-14')]))
        self.register('Demo Chen', 'Another')
        self.register('Other Test', 'Friend', end='2032-01-14')
        self.assertEqual(self.summary(), dict(matched=2, review=0, missing=0))

    def web(self):
        self.php("""session_id('demo'); require 'app.php';
                   $db->exec("INSERT INTO admins VALUES(1,'demo','sample')");
                   $_SESSION=['admin_id'=>1,'auth_stamp'=>'sample','csrf'=>'demo','admin_hotel_id'=>1];""")
        server = subprocess.Popen(['php', '-d', 'session.save_path=.', '-d', 'upload_tmp_dir=.', '-S',
                                   '127.0.0.1:0'], cwd=self.root, stderr=subprocess.PIPE, text=True)
        self.addCleanup(server.stderr.close)
        self.addCleanup(server.wait, 3)
        self.addCleanup(server.terminate)
        self.port = int(re.search(r'127.0.0.1:(\d+)', server.stderr.readline())[1])

    def request(self, raw=None, filename='test.json', action='orders_import', csrf='demo', hotel=1,
                url='/admin.php?view=orders&hotel_id=1&lang=en', session=True):
        headers = {'Cookie': 'hotel_v3=demo'} if session else {}
        conn = http.client.HTTPConnection('127.0.0.1', self.port, timeout=5)
        body = None
        if raw is not None:
            headers['Content-Type'] = 'multipart/form-data; boundary=ORDERS'
            fields = dict(action=action, csrf=csrf, hotel_id=hotel)
            body = ''.join(f'--ORDERS\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                           for k, v in fields.items())
            body += (f'--ORDERS\r\nContent-Disposition: form-data; name="orders_file"; filename="{filename}"\r\n'
                     f'Content-Type: application/octet-stream\r\n\r\n{raw}\r\n--ORDERS--\r\n')
            body = body.encode()
        conn.request('POST' if body else 'GET', url, body=body, headers=headers)
        result = conn.getresponse()
        text = result.read().decode()
        conn.close()
        self.assertNotIn('Fatal error', text)
        self.assertNotIn('Warning:', text)
        return text

    def test_admin_json_upload_clear_and_scope(self):
        self.web()
        data = json.dumps(snapshot(orders=[order(guest_name='<b>Chen</b>')]))
        self.assertNotIn('orders_file', self.request(data, session=False))
        self.assertIsNone(self.summary())
        self.request(data, csrf='bad')
        self.request(data, hotel=2)
        self.assertIsNone(self.summary())
        page = self.request(data)
        self.assertIn('name="orders_file"', page)
        self.assertIn('name="csrf"', page)
        self.assertIn('&lt;b&gt;Chen&lt;/b&gt;', page)
        self.assertNotIn('<b>Chen</b>', page)
        self.assertIn('Not registered', page)
        self.assertIn('未登记', self.request(url='/admin.php?view=orders&hotel_id=1&lang=zh'))
        self.assertIn('未登録', self.request(url='/admin.php?view=orders&hotel_id=1&lang=ja'))
        self.assertEqual(self.summary()['missing'], 1)
        self.request('', action='orders_clear')
        self.assertIsNone(self.summary())
        self.assertFalse(list((self.root / 'private/orders').iterdir()))
        self.assertEqual(self.request(url='/orders_import.php'), '')

    def test_admin_csv_upload_validates_all_rows(self):
        self.web()
        header = '\ufeffhotel_id,hotel_slug,from,to,generated_at,complete,id,check_in,check_out,guest_count,guest_name\r\n'
        prefix = f'1,demo-one,{DAY},{END},{stamp(-25)},true,'
        line = prefix + f'one,{DAY},{END},2,"Chen, Demo"\r\n'
        two = prefix + f'two,{DAY},{END},1,山田太郎\r\n'
        for bad in [header, header+line+line, header+line+two.replace('demo-one', 'demo-two'),
                    header+line+two.replace(',1,山田', ',1.9,山田'), header+line.replace('Demo"', 'Demo')]:
            self.request(bad, 'test.csv')
            self.assertIsNone(self.summary())
        page = self.request(header+line+two, 'test.csv')
        self.assertIn('Chen, Demo', page)
        self.assertIn('山田太郎', page)
        self.assertIn('hotel_id,hotel_slug,from,to,generated_at,complete,id,check_in,check_out,guest_count,guest_name', page)
        self.assertEqual(self.summary()['missing'], 2)

    def test_real_backup_restore_requires_resync(self):
        self.db.execute("INSERT INTO admins VALUES(1,'demo','sample')")
        self.db.commit()
        self.load(snapshot())
        self.php("require 'app.php';require 'backup.php';require 'auto_backup.php';"
                 "$path=make_backup();backup_restore_path($path);")
        self.assertIsNone(self.summary())
        self.load(snapshot())
        self.assertEqual(self.summary()['missing'], 1)

    def test_maintenance_is_not_successful_sync(self):
        (self.root / 'private/update-maintenance.json').write_text('{}')
        self.load(snapshot(), ok=False)

    def test_failed_publication_preserves_previous_file(self):
        self.load(snapshot())
        self.db.execute("CREATE TRIGGER fail_update BEFORE INSERT ON settings BEGIN SELECT RAISE(ABORT,'bad'); END")
        self.db.commit()
        self.load(snapshot(orders=[], generated_at=stamp()), ok=False)
        self.assertEqual(self.summary()['missing'], 1)
        self.assertEqual(len(list((self.root / 'private/orders').iterdir())), 1)

    def test_panel_arrival_filter_and_pagination(self):
        self.web()
        first = [order(id=f'A{n:02d}') for n in range(50)]
        self.load(snapshot(orders=first+[order(id='B99', check_in='2032-01-11')]))
        root = '/admin.php?view=orders&hotel_id=1&lang=en'
        page = self.request(url=root)
        self.assertIn('A00', page)
        self.assertNotIn('B99', page)
        self.assertIn('B99', self.request(url=root+'&orders_page=2'))
        page = self.request(url=root+'&orders_day=2032-01-11')
        self.assertIn('B99', page)
        self.assertNotIn('A00', page)
        self.assertNotIn('A00', self.request(url=root+'&orders_day=2032-02-01'))

    def test_sync_pages_checks_provider_completeness_before_publish(self):
        self.load(snapshot())
        data = snapshot(generated_at=stamp(-10))
        page = dict(data, complete=False, next='more', total=2)
        last = dict(data, next=None, total=2, orders=[order(id='more')])

        def sync(pages):
            (self.root / 'pages.json').write_text(json.dumps(pages))
            return self.php("""require 'app.php';require 'orders.php';
                try {
                    $n=orders_sync_pages(1,'2032-01-10','2032-01-13',
                       static function(int $id,string $slug,string $from,string $to,?string $cursor){
                           $pages=json_decode(file_get_contents('pages.json'),true);
                           return $pages[$cursor??'start']??null;
                       });
                    echo $n;
                }catch(Throwable $e){echo 'rejected';}""")
        for invalid in [None, dict(last, total=3), dict(last, hotel_id=2), dict(last, to='2032-01-14'),
                        dict(last, generated_at=stamp()), dict(last, complete=False, next='more')]:
            self.assertEqual(sync({'start': page, 'more': invalid}), 'rejected')
            self.assertEqual(self.summary()['missing'], 1)
        self.assertEqual(sync({'start': page, 'more': last}), '2')
        self.assertEqual(self.summary()['missing'], 2)

    def test_split_panel_points_to_originals(self):
        self.web()
        self.load(snapshot())
        first = self.register('Demo Chen')
        second = self.register('Friend Two')
        page = self.request()
        self.assertIn('Split registrations', page)
        for ref in (first, second):
            self.assertIn('view=records&amp;hotel_id=1&amp;q='+ref, page)
        self.assertNotIn('PRIVATE', page)
        self.assertEqual(self.db.execute('SELECT count(*) FROM integration_outbox').fetchone()[0], 0)

    def test_include_files_are_not_endpoints(self):
        self.web()
        for file in ['orders.php', 'orders_panel.php', 'orders_import.php']:
            self.assertEqual(self.request(url='/'+file, session=False), '')

    def test_home_only_counts_today_and_selected_hotel(self):
        self.web()
        start = self.php("require 'app.php';echo date('Y-m-d');")
        end = (dt.date.fromisoformat(start) + dt.timedelta(days=1)).isoformat()
        self.load(snapshot(**{'from': start, 'to': start}, orders=[order(check_in=start, check_out=end)]))
        page = self.request(url='/admin.php?view=home&lang=en')
        self.assertIn('Matched / Review / Missing 0 / 0 / 1', page)
        self.assertIn('No current data', page)
        self.register('Demo Chen', 'Another', start=start, end=end)
        page = self.request(url='/admin.php?view=home&lang=en')
        self.assertIn('Matched / Review / Missing 1 / 0 / 0', page)
        self.assertNotIn('Demo Chen', page)

    def test_concurrent_imports_never_rewind(self):
        candidates = [snapshot(generated_at=stamp(-300+i*10), orders=[order(id=f'order-{i}')]) for i in range(8)]
        workers = []
        for data in candidates:
            worker = subprocess.Popen(['php', 'orders_import.php', '1'], cwd=self.root, text=True,
                                      stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            worker.stdin.write(json.dumps(data))
            worker.stdin.close()
            worker.stdin = None
            workers.append(worker)
        for worker in workers:
            worker.communicate(timeout=10)
        self.assertEqual(workers[-1].returncode, 0)
        self.assertEqual(self.report()['rows'][0]['id'], 'order-7')
        self.assertEqual(len(list((self.root / 'private/orders').iterdir())), 1)

    def test_reversed_name_is_a_duplicate_warning_not_two_verified_guests(self):
        self.load(snapshot())
        self.register('Demo Chen')
        self.register('Ｃｈｅｎ, Demo')
        self.assertEqual(self.summary()['review'], 1)
        row, = self.report()['rows']
        self.assertIn('duplicate', row['issues'])
        self.assertEqual(row['registered'], 2)


if __name__ == '__main__':
    unittest.main()
