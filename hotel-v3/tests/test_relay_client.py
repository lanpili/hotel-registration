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

MSG = dict(id=1, type='message_created', message_id='m1', conversation_id='c1')
REG = dict(id=2, type='registration_changed', invitation_id=1, hotel_id=2,
           stay_code='ABC', registered=1, expected=2, confirmed=None)


class RelayTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.api = Mock()
        self.api.marker.return_value = b'opaque'
        self.api.events.return_value = [MSG, REG]

    def test_ack_loss_and_stale_replay(self):
        q = r.Queue(self.home)
        def fail(ids):
            self.assertEqual(ids, [1, 2])
            self.assertEqual(r.Queue(self.home).pending(), [MSG, REG])
            raise OSError()
        self.api.ack.side_effect = fail
        with self.assertRaises(OSError):
            r.Poller(q, self.api).tick(0)
        q.done(1)
        self.api.ack.side_effect = None
        r.Poller(r.Queue(self.home), self.api).tick(1)
        self.assertEqual(q.pending(), [REG])
        self.assertEqual(self.api.ack.call_count, 2)

    def test_idle_change_and_missed_marker(self):
        poll = r.Poller(r.Queue(self.home), self.api)
        self.api.events.return_value = []
        poll.tick(0)
        poll.tick(15)
        self.assertEqual(self.api.events.call_count, 1)
        self.api.marker.return_value = b'changed'
        poll.tick(30)
        self.assertEqual(self.api.events.call_count, 2)
        self.api.events.return_value = [MSG]
        poll.tick(330)
        self.assertEqual(poll.queue.pending(), [MSG])
        poll.tick(345)  # next page even with identical marker
        self.assertEqual(self.api.events.call_count, 4)
    def test_bad_batch_never_acked(self):
        poll = r.Poller(r.Queue(self.home), self.api)
        self.api.events.return_value = [MSG, dict(REG, guest='private')]
        with self.assertRaises(ValueError):
            poll.tick(0)
        self.api.ack.assert_not_called()
        self.assertEqual(poll.queue.pending(), [])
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
    def config(self):
        path = self.home / 'config.json'
        path.write_text(json.dumps(dict(api='https://example.invalid/sub/relay_api.php',
                                        marker='marker.txt', relay_token='synthetic-' * 4)))
        path.chmod(0o600)
        return path

    def test_nested_endpoint(self):
        path = self.config()
        path.write_text(path.read_text().replace('relay_api.php','api/v1/registrations.php?route=relay'))
        api = r.Relay(path)
        self.assertEqual(api.static, '/sub/marker.txt')
        self.assertEqual(api.endpoint, '/sub/api/v1/registrations.php?route=relay')
        path.write_text(path.read_text().replace('route=relay','route=other'))
        with self.assertRaises(ValueError): r.Relay(path)

    def test_transport(self):
        path = self.config()
        path.chmod(0o644)
        with self.assertRaises(PermissionError):
            r.Relay(path)
        path.chmod(0o600)
        api = r.Relay(path)
        with patch('http.client.HTTPSConnection') as conn:
            response = conn.return_value.getresponse.return_value
            response.status = 200
            response.read.side_effect = [b'opaque', json.dumps({'events':[MSG]}).encode(), b'{"acked":1}']
            self.assertEqual(api.marker(), b'opaque')
            self.assertEqual(api.events(), [MSG])
            api.ack([1])
            marker, get, post = conn.return_value.request.call_args_list
            self.assertNotIn('Authorization', marker.kwargs['headers'])
            self.assertEqual(get.kwargs['headers']['Authorization'], 'Bearer ' + 'synthetic-' * 4)
            self.assertEqual(json.loads(post.kwargs['body']), {'ack':[1]})
            response.status = 302
            with self.assertRaises(r.Failure):
                api.events()
            self.assertEqual(conn.return_value.request.call_count, 4)
        path.write_text(path.read_text().replace('https:', 'http:'))
        result = self.cli('run')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('synthetic', result.stderr)
    def test_daemon_backoff_and_recovery(self):
        self.config()
        with patch.object(sys, 'argv', ['relay_client.py', '--home', str(self.home), 'run']), \
                patch('http.client.HTTPSConnection') as conn, patch('time.sleep') as sleep, \
                patch('sys.stderr') as err, patch('os.umask'):
            response = conn.return_value.getresponse.return_value
            response.getheader.return_value = '45'
            response.read.side_effect = [b'x', b'{"events":[]}']
            type(response).status = PropertyMock(side_effect=[429,503,200,200])
            sleep.side_effect = [None, None, KeyboardInterrupt]
            with self.assertRaises(KeyboardInterrupt):
                r.main()
            self.assertEqual([c.args[0] for c in sleep.call_args_list], [45, 60, 15])
            self.assertNotIn('synthetic', str(err.mock_calls))
    def test_missing_static_file_still_catches_up(self):
        self.api.marker.side_effect = FileNotFoundError()
        self.api.events.return_value = []
        poll = r.Poller(r.Queue(self.home), self.api)
        for now in (0, 30, 300):
            with self.assertRaises(FileNotFoundError):
                poll.tick(now)
        self.assertEqual(self.api.events.call_count, 2)
    def test_wake_file_only_for_new_work(self):
        poll = r.Poller(r.Queue(self.home), self.api)
        poll.tick(0)
        wake = self.home / 'wake'
        self.assertTrue(wake.is_file())
        self.assertEqual(wake.read_bytes(), b'')
        wake.unlink()
        poll.tick(15)
        self.assertFalse(wake.exists())

    def test_local_failure_no_ack(self):
        q = r.Queue(self.home)
        with patch.object(q, 'store', side_effect=OSError()), self.assertRaises(OSError):
            r.Poller(q, self.api).tick(0)
        self.api.ack.assert_not_called()
    def test_changed_marker_reverts_after_failure(self):
        poll = r.Poller(r.Queue(self.home), self.api)
        self.api.marker.side_effect = [b'a', b'b', b'a']
        self.api.events.side_effect = [[], OSError(), [MSG]]
        poll.tick(0)
        with self.assertRaises(OSError):
            poll.tick(15)
        poll.tick(45)
        self.assertEqual(poll.queue.pending(), [MSG])

if __name__ == '__main__':
    unittest.main()
