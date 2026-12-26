"""Receive hotel relay notifications into a private, durable local inbox."""
import argparse
import http.client
import json
import os
import re
import sqlite3
import stat
import sys
import time
from contextlib import closing
from pathlib import Path
from urllib.parse import urlsplit


def unique_object(pairs):
    obj = dict(pairs)
    if len(obj) != len(pairs):
        raise ValueError()
    return obj


def parse_json(text):
    try:
        return json.loads(text, object_pairs_hook=unique_object)
    except (ValueError, RecursionError):
        raise ValueError() from None


def validate(e):
    if (not isinstance(e, dict) or type(e.get('id')) is not int or not 0 < e['id'] < 2**63
            or type(e.get('timestamp')) is not int or not 0 <= e['timestamp'] < 2**63):
        raise ValueError()
    if e.get('type') == 'message_created':
        fields = {'message_id', 'conversation_id'}
    elif e.get('type') == 'reservation_updated':
        fields = {'reservation_code', 'stay_code'}
    else:
        raise ValueError()
    if (set(e) != fields | {'id', 'timestamp', 'type'}
            or not all(isinstance(e[k], str) and 0 < len(e[k]) <= 512
                       and e[k].isprintable() and e[k] == e[k].strip() for k in fields)):
        raise ValueError()


def consistent(event, row):
    if (not isinstance(row, dict) or type(row.get('property_id')) is not int
            or not 0 < row['property_id'] < 2**63
            or any(row.get(k) != event[k] for k in ('reservation_code', 'stay_code'))):
        return False
    counts = row.get('registration_progress')
    if not isinstance(counts, str) or not re.fullmatch(r'(0|[1-9][0-9]{0,17})/[1-9][0-9]{0,17}', counts):
        return False
    n, total = map(int, counts.split('/'))
    status = 'pending' if not n else 'complete' if n == total else 'partial'
    return (n <= total and row.get('registration_status') == status
            and row.get('registration_remaining') == str(total - n))


class Queue:
    def __init__(self, home):
        self.path = home / 'queue.sqlite3'

    def connect(self):
        db = sqlite3.connect(self.path)
        db.execute('PRAGMA synchronous=FULL')
        db.execute('CREATE TABLE IF NOT EXISTS queue(id TEXT PRIMARY KEY, payload TEXT)')

        db.execute('CREATE TABLE IF NOT EXISTS progress(singleton INTEGER PRIMARY KEY, high INTEGER)')
        db.execute('CREATE TABLE IF NOT EXISTS registration('
                   'property_id INTEGER, stay TEXT, counts TEXT, PRIMARY KEY(property_id, stay))')
        db.execute('CREATE TABLE IF NOT EXISTS recheck(id INTEGER PRIMARY KEY, due REAL)')
        return db

    def cursor(self):
        with closing(self.connect()) as db:
            return db.execute('SELECT COALESCE(MAX(high),0) FROM progress').fetchone()[0]

    def store(self, events, high=None, floor=0):
        with closing(self.connect()) as db, db:
            if high is not None:
                db.execute('BEGIN IMMEDIATE')
                cursor = db.execute('SELECT COALESCE(MAX(high),0) FROM progress').fetchone()[0]
                if high <= cursor:
                    return
                events = [event for event in events if event['id'] > cursor]
                if floor > cursor:
                    events.insert(0, dict(id=f'hostex:{cursor + 1}-{floor}', type='hostex_recovery',
                                          missing_from=cursor + 1, missing_to=floor))
            inserted = db.executemany(
                'INSERT OR IGNORE INTO queue VALUES (?, ?)',
                ((str(e['id']), json.dumps(e)) for e in events)).rowcount
            if high is not None:
                db.execute('INSERT OR REPLACE INTO progress VALUES (1, ?)', (high,))
        if inserted:
            try:
                self.path.with_name('wake').touch(mode=0o600)
            except OSError:
                print('Wake signal unavailable; check pending.', file=sys.stderr)

    def pending(self):
        with closing(self.connect()) as db:
            return [json.loads(row[0]) for row in db.execute(
                'SELECT payload FROM queue WHERE payload IS NOT NULL ORDER BY rowid')]

    def compare_registration(self, event_id, verified, review, *, now=None):
        """Single consumer: compare a fresh verified Hostex projection, never send."""
        with closing(self.connect()) as db, db:
            if type(event_id) is not int:
                raise ValueError()
            row = db.execute('SELECT payload FROM queue WHERE id=?', (event_id,)).fetchone()
            if not row or not row[0]:
                raise ValueError()
            event = json.loads(row[0])
            validate(event)
            if event['type'] != 'reservation_updated' or not consistent(event, verified):
                return False
            key = verified['property_id'], event['stay_code']
            counts = verified['registration_progress']
            previous = db.execute('SELECT counts FROM registration WHERE property_id=? AND stay=?',
                                  key).fetchone()
            delta = int(counts.split('/')[0]) - int(previous[0].split('/')[0]) if previous else None
            if delta is not None and delta < 0:
                return False  # Possible stale read or correction: never lower the watermark.
            if delta == 0:
                now = time.time() if now is None else now
                db.execute('INSERT OR IGNORE INTO recheck VALUES (?,?)', (event_id, now + 60))
                if now < db.execute('SELECT due FROM recheck WHERE id=?', (event_id,)).fetchone()[0]:
                    return False
            elif previous:
                if review(event_id, *key, previous[0], counts) is not True:
                    return False
            db.execute('INSERT OR REPLACE INTO registration VALUES (?,?,?)', (*key, counts))
            db.execute('DELETE FROM recheck WHERE id=?', (event_id,))
            db.execute('UPDATE queue SET payload=NULL WHERE id=?', (event_id,))
            return True

    def reconcile_hostex(self, reconcile):
        """Single consumer: only verified reconciliation retires a gap."""
        for task in self.pending():
            if task['type'] == 'hostex_recovery':
                if reconcile(task['missing_from'], task['missing_to']) is not True:
                    return
                self.done(task['id'])

    def done(self, key):
        with closing(self.connect()) as db, db:
            db.execute('DELETE FROM recheck WHERE id=?', (key,))
            if not db.execute('UPDATE queue SET payload=NULL WHERE id=?', (key,)).rowcount:
                raise ValueError()


def snapshot(data):
    doc = parse_json(data.decode('utf-8'))
    if (not isinstance(doc, dict) or set(doc) != {'v', 'events', 'floor', 'high'}
            or any(type(doc[k]) is not int for k in ('v', 'floor', 'high'))
            or doc['v'] != 1 or not 0 <= doc['floor'] < 2**63
            or not isinstance(doc['events'], list) or len(doc['events']) > 100):
        raise ValueError()
    # Retiring legacy registration rows can leave older messages in the window.
    last = 0
    for event in doc['events']:
        validate(event)
        if event['id'] <= last:
            raise ValueError()
        last = event['id']
    if max(last, doc['floor']) != doc['high']:
        raise ValueError()
    return doc


class Poller:
    def __init__(self, queue, api):
        self.queue = queue
        self.api = api

        self.static_polls = 0

    def tick(self, now):
        self.static_polls += 1
        if self.static_polls % 20 == 0:
            self.api.conditions = {}
        data = self.api.request()
        if data is not None:
            self.api.conditions = {}
            doc = snapshot(data)
            self.queue.store(doc['events'], doc['high'], doc['floor'])
            self.api.conditions = self.api.next_conditions


def private(path, directory=False):
    info = path.lstat()
    kind = stat.S_ISDIR if directory else stat.S_ISREG
    if not kind(info.st_mode) or info.st_mode & 0o077 or info.st_uid != os.getuid():
        raise PermissionError()


class AccessDenied(Exception):
    pass


class Failure(Exception):
    def __init__(self, retry=None):
        self.retry = int(retry) if isinstance(retry, str) and re.fullmatch('[0-9]{1,8}', retry) else 0


class Relay:
    def __init__(self, path):
        private(path)
        config = parse_json(path.read_text(encoding='utf-8'))
        if (not isinstance(config, dict) or set(config) != {'url'}
                or not all(isinstance(v, str) for v in config.values())
                or not re.fullmatch(r'https://(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:.]+\])(?::[0-9]{1,5})?/(?:[A-Za-z0-9_.~-]+/)*events-[0-9a-f]{48}\.txt', config['url'])):
            raise ValueError()
        url = urlsplit(config['url'])
        if not url.hostname or url.port == 0 or {'.', '..'} & set(url.path.split('/')):
            raise ValueError()
        if ':' not in url.hostname and (len(url.hostname) > 253 or any(
                not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                for label in url.hostname.rstrip('.').split('.')) or url.hostname.endswith('..')):
            raise ValueError()
        self.host, self.port = url.hostname, url.port
        self.static = url.path
        self.conditions = {}
        self.next_conditions = {}

    def request(self):
        headers = {'Cache-Control': 'no-cache', **self.conditions}
        with closing(http.client.HTTPSConnection(self.host, self.port, timeout=10)) as conn:
            conn.request('GET', self.static, headers=headers)
            response = conn.getresponse()
            status = response.status
            if status in (401, 403, 404, 410):
                raise AccessDenied()
            if status == 304 and self.conditions:
                return None
            if status != 200:
                raise Failure(response.getheader('Retry-After'))
            self.next_conditions = {}
            for source, target in [('ETag', 'If-None-Match'), ('Last-Modified', 'If-Modified-Since')]:
                value = response.getheader(source)
                if isinstance(value, str) and re.fullmatch(r'[ -~]{1,512}', value):
                    self.next_conditions[target] = value
            data = response.read(1048577)
            if not data or len(data) > 1048576:
                raise Failure()
            return data


def pause_for_access():
    print('Relay paused (HTTP 401/403/404/410); check access and follow recovery instructions.',
          file=sys.stderr, flush=True)
    # Stay alive even under restart-always supervision.
    while True:
        time.sleep(3600)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    parser.add_argument('--home', type=Path, default=Path.home() / '.hotel-relay')
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('run')
    commands.add_parser('pending')
    commands.add_parser('done').add_argument('id')
    args = parser.parse_args()
    private(args.home, True)
    queue = Queue(args.home)
    if args.command == 'pending':
        print(json.dumps(queue.pending()))
    elif args.command == 'done':
        queue.done(args.id)
    else:
        paused = args.home / 'auth-paused'
        if paused.exists():
            pause_for_access()
        poll = Poller(queue, Relay(args.home / 'config.json'))
        delay = 15
        while True:
            try:
                poll.tick(time.monotonic())
            except AccessDenied:
                try:
                    paused.touch(mode=0o600)
                except OSError:
                    print('Cannot persist relay pause; disable automatic restarts.', file=sys.stderr)
                pause_for_access()
            except (Failure, OSError, sqlite3.Error, http.client.HTTPException,
                    ValueError, KeyError, TypeError) as exc:
                delay = min(900, delay * 2)
                wait = max(delay, getattr(exc, 'retry', 0))
                print('Relay unavailable; retry in %d seconds.' % wait, file=sys.stderr)
                time.sleep(wait)
            else:
                delay = 15
                time.sleep(delay)


if __name__ == '__main__':
    try:
        main()
    except Exception:
        sys.exit('Relay command failed; check private files and arguments.')