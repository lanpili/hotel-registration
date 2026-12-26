import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import Mock, PropertyMock, patch

SCRIPT = Path(__file__).resolve().parents[2] / 'tools/relay-client/relay_client.py'
spec = importlib.util.spec_from_file_location('relay_client', SCRIPT)
r = importlib.util.module_from_spec(spec)
if SCRIPT.exists():
    spec.loader.exec_module(r)

MSG = dict(id=1, type='message_created', message_id='m1', conversation_id='c1', timestamp=123)
REG = dict(id=2, type='registration_changed', stay_code='ABC', timestamp=123)


class RelayTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)

    def cli(self, *args):
        return subprocess.run([sys.executable, str(SCRIPT), '--home', str(self.home), *args],
                              text=True, capture_output=True)

    def test_offline_cli(self):
        r.Queue(self.home).store([MSG, REG])
        self.assertEqual(self.cli('pending').stdout.strip(), json.dumps([MSG, REG]))
        self.assertEqual(self.cli('done', '1').returncode, 0)
        self.assertEqual(json.loads(self.cli('pending').stdout), [REG])
        self.assertNotEqual(self.cli('done', '99').returncode, 0)
        self.home.chmod(0o755)
        self.assertNotEqual(self.cli('pending').returncode, 0)

    key = 'ab' * 32
    filename = 'events-' + 'cd' * 24 + '.txt'
    url = 'https://example.invalid/sub/' + filename

    def config(self, **changes):
        path = self.home / 'config.json'
        config = dict(url=self.url)
        config.update(changes)
        path.write_text(json.dumps(config))
        path.chmod(0o600)
        return path

    def relay(self):
        return r.Relay(self.config())

    def test_transport(self):
        path = self.config()
        path.chmod(0o644)
        with self.assertRaises(PermissionError):
            r.Relay(path)
        api = self.relay()
        for url in ('http:' + self.url[6:], self.url + '?x', self.url + '#',
                    self.url.replace('cd', 'CD'), self.url.replace('//', '//a@'), self.url[:-1]):
            with self.assertRaises(ValueError):
                r.Relay(self.config(url=url))
        for bad in (dict(extra=True), dict(bot_key=self.key), dict(bot_key=self.key[:-1])):
            with self.assertRaises(ValueError):
                r.Relay(self.config(**bad))
        with patch('http.client.HTTPSConnection') as conn:
            for status in (302, 307):
                conn.return_value.getresponse.return_value.status = status
                with self.assertRaises(r.Failure):
                    r.Poller(r.Queue(self.home), api).tick(0)
            self.assertEqual(conn.return_value.request.call_count, 2)

    def test_access_denied_pauses_across_restart(self):
        for status in (401, 403, 404, 410):
            api = self.relay()
            with self.subTest(status=status), patch('os.umask'), patch('sys.stderr') as err, \
                    patch.object(sys, 'argv', ['relay_client.py', '--home', str(self.home), 'run']), \
                    patch('http.client.HTTPSConnection') as conn, patch('time.sleep') as sleep:
                response = conn.return_value.getresponse.return_value
                response.status = status
                response.reason = api.static + self.key
                for _ in range(2):
                    sleep.side_effect = [None, KeyboardInterrupt]
                    with self.assertRaises(KeyboardInterrupt):
                        r.main()
                self.assertEqual(conn.return_value.request.call_count, 1)
                response.read.assert_not_called()
                log = str(err.mock_calls)
                self.assertIn('paused', log)
                for secret in (self.key, self.filename, '/sub/', str(self.home)):
                    self.assertNotIn(secret, log)
                (self.home / 'auth-paused').unlink()

    def test_daemon_backoff_and_recovery(self):
        self.config()
        with patch.object(sys, 'argv', ['relay_client.py', '--home', str(self.home), 'run']), \
                patch('http.client.HTTPSConnection') as conn, patch('time.sleep') as sleep, \
                patch('sys.stderr') as err, patch('os.umask'):
            response = conn.return_value.getresponse.return_value
            response.getheader.return_value = '45'
            response.read.return_value = self.frame([])
            type(response).status = PropertyMock(side_effect=[429,503,200])
            sleep.side_effect = [None, None, KeyboardInterrupt]
            with self.assertRaises(KeyboardInterrupt):
                r.main()
            self.assertEqual([c.args[0] for c in sleep.call_args_list], [45, 60, 15])
            self.assertNotIn(self.key, str(err.mock_calls))

    def frame(self, events, floor=0, **changes):
        data = dict(v=1, floor=floor, high=events[-1]['id'] if events else floor, events=events)
        data.update(changes)
        return json.dumps(data).encode()

    def test_static_validator_collision(self):
        poll = r.Poller(r.Queue(self.home), self.relay())
        with patch('http.client.HTTPSConnection') as conn:
            response = conn.return_value.getresponse.return_value
            response.getheader.return_value = 'same'
            response.read.side_effect = [self.frame([]), self.frame([MSG]), self.frame([REG])]
            for i in range(1, 41):
                response.status = 200 if i in (1, 20, 40) else 304
                poll.tick(i * 15)
                req = conn.return_value.request.call_args
                self.assertEqual(req.args, ('GET', '/sub/' + self.filename))
                headers = req.kwargs['headers']
                for name in ('If-None-Match', 'If-Modified-Since'):
                    self.assertEqual(name in headers, response.status == 304)
            self.assertEqual(conn.return_value.request.call_count, 40)
            self.assertEqual(poll.queue.cursor(), 2)

    def test_static_only(self):
        poll = r.Poller(r.Queue(self.home), self.relay())
        with patch('http.client.HTTPSConnection') as conn:
            response = conn.return_value.getresponse.return_value
            response.status = 200
            response.getheader.return_value = '"v1"'
            response.read.return_value = self.frame([REG])
            poll.tick(0)
            response.status = 304
            poll.tick(315)
            first, second = conn.return_value.request.call_args_list
            self.assertEqual(first.args, ('GET', '/sub/' + self.filename))
            self.assertNotIn(self.key, str(conn.mock_calls))
            self.assertEqual(second.kwargs['headers']['If-None-Match'], '"v1"')
        self.assertEqual(poll.queue.pending(), [dict(REG, timestamp=123)])
        poll.queue.done(2)
        api = self.relay()
        api.request = Mock(return_value=self.frame([MSG]))
        r.Poller(r.Queue(self.home), api).tick(0)
        self.assertEqual(poll.queue.pending(), [])

    def test_gap_survives_restart_and_replay(self):
        api = self.relay()
        api.request = Mock(side_effect=[self.frame([REG], floor=1), self.frame([MSG]),
                                        self.frame([REG], floor=1), self.frame([dict(MSG, id=6)], floor=5)])
        q = r.Queue(self.home)
        r.Poller(q, api).tick(0)
        gap = dict(id='hostex:1-1', type='hostex_recovery', missing_from=1, missing_to=1)
        self.assertEqual(q.pending(), [gap, dict(REG, timestamp=123)])
        q.done(2)
        wake = self.home / 'wake'
        wake.unlink()
        for _ in range(2):
            r.Poller(r.Queue(self.home), api).tick(0)
        self.assertEqual(q.cursor(), 2)
        self.assertFalse(wake.exists())
        self.assertEqual(q.pending(), [gap])
        self.assertEqual(self.cli('done', gap['id']).returncode, 0)
        r.Poller(q, api).tick(0)
        self.assertEqual(q.pending(), [dict(gap, id='hostex:3-5', missing_from=3, missing_to=5),
                                       dict(MSG, id=6, timestamp=123)])

    def test_hostex_requires_verified_success(self):
        q = r.Queue(self.home)
        q.store([], 4, 4)
        reconcile = Mock(side_effect=[OSError(), False, True])
        with self.assertRaises(OSError):
            q.reconcile_hostex(reconcile)
        q.reconcile_hostex(reconcile)
        self.assertEqual(len(q.pending()), 1)
        q.reconcile_hostex(reconcile)
        q.reconcile_hostex(reconcile)
        self.assertEqual(q.pending(), [])
        self.assertEqual(reconcile.call_count, 3)
        reconcile.assert_called_with(1, 4)

    def test_bad_snapshot_never_committed_or_recovered(self):
        api = self.relay()
        poll = r.Poller(r.Queue(self.home), api)
        for data in (b'opaque', self.frame([REG, MSG]),
                     self.frame([dict(MSG, guest='private')]), self.frame([dict(MSG, timestamp=-1)])):
            api.request = Mock(return_value=data)
            with self.assertRaises(ValueError):
                poll.tick(0)
        self.assertEqual(poll.queue.pending(), [])

    def test_strict_snapshot(self):
        for data in (self.frame([], v=True), self.frame([], floor=False),
                     self.frame([], floor=2**63), self.frame([], extra=0),
                     self.frame([MSG], high=2), self.frame([MSG, MSG]),
                     self.frame([dict(MSG, id=i) for i in range(1, 102)]),
                     self.frame([]).replace(b'"v":', b'"v":1,"v":'), b'[' * 2000):
            with self.subTest(data=data[:60]), self.assertRaises(ValueError):
                r.snapshot(data)
        for event in (dict(MSG, message_id=3), dict(MSG, conversation_id='\n'),
                      dict(MSG, id=True), dict(REG, timestamp=False), dict(REG, status='complete'),
                      dict(REG, stay_code=' '), dict(MSG, message_id='x'*4096),
                      dict(REG, stay_code='\ud800'), dict(MSG, type='hostex_recovery')):
            with self.subTest(field=str(event)[:90]), self.assertRaises(ValueError):
                r.snapshot(self.frame([event]))

    def test_registration_identity(self):
        current=dict(REG,reservation_code='R-2',property_id=91,status='partial')
        r.validate(current)
        r.validate(REG)
        for bad in [dict(current,property_id=True),dict(current,registered=1),dict(current,status='unknown'),dict(current,reservation_code='')]:
            with self.assertRaises(ValueError):r.validate(bad)

    def test_strict_url(self):
        for host in ('bad\\host', 'host:', 'host:0', 'host:65536', '..', '%61', 'bad\x00host'):
            with self.subTest(host=host), self.assertRaises(ValueError):
                r.Relay(self.config(url=self.url.replace('example.invalid', host)))
        path = self.config()
        path.write_text('{"url":"ignored","url":' + json.dumps(self.url) + '}')
        with self.assertRaises(ValueError):
            r.Relay(path)

    def test_unsafe_validator_not_forwarded(self):
        poll = r.Poller(r.Queue(self.home), self.relay())
        with patch('http.client.HTTPSConnection') as conn:
            response = conn.return_value.getresponse.return_value
            response.status = 200
            response.read.return_value = self.frame([])
            response.getheader.return_value = 'bad\r\n injected'
            poll.tick(0)
            poll.tick(15)
            self.assertEqual(conn.return_value.request.call_args.kwargs['headers'],
                             {'Cache-Control': 'no-cache'})

    def test_failed_commit_does_not_cache_validator(self):
        poll = r.Poller(r.Queue(self.home), self.relay())
        with patch('http.client.HTTPSConnection') as conn:
            response = conn.return_value.getresponse.return_value
            response.status = 200
            response.getheader.return_value = '"v1"'
            response.read.return_value = self.frame([MSG])
            with patch.object(poll.queue, 'store', side_effect=OSError()), self.assertRaises(OSError):
                poll.tick(0)
            poll.tick(15)
            self.assertNotIn('If-None-Match', conn.return_value.request.call_args.kwargs['headers'])
            self.assertEqual(poll.queue.pending(), [dict(MSG, timestamp=123)])

if __name__ == '__main__':
    unittest.main()