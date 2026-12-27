"""Receive hotel relay notifications into a private, durable local inbox."""
import argparse
import hashlib
import http.client
import json
import os
import re
import sqlite3
import stat
import sys
import time
from contextlib import closing
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlsplit

CLIENT_VERSION = '4.2.5'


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


# A full projection is private and obtained directly from Hostex, never from TXT.
# Retain a fingerprint, not the guest name, conversation or bearer link.
BINDING = ('reservation_code', 'stay_code', 'property_id', 'status', 'check_in_date',
           'check_out_date', 'number_of_guests', 'registration_link', 'conversation_id',
           'guest_name', 'channel_type', 'channel_id')
JST = timezone(timedelta(hours=9))


def stay_binding(row, now):
    try:
        start, end = (date.fromisoformat(row[k]) for k in ('check_in_date', 'check_out_date'))
    except (KeyError, TypeError, ValueError):
        return None
    link = row.get('registration_link')
    if (start >= end or row['check_in_date'] != start.isoformat() or row['check_out_date'] != end.isoformat()
            or now >= datetime(end.year, end.month, end.day, 11, tzinfo=JST).timestamp()
            or row.get('status') != 'accepted' or type(row.get('number_of_guests')) is not int
            or not 1 <= row['number_of_guests'] <= 10000 or not isinstance(link, str)
            or not re.fullmatch(r'https://[A-Za-z0-9.-]+(?::443)?/(?:[A-Za-z0-9._~%-]+/)*\?r=[A-Za-z0-9_-]{16}', link)):
        return None
    return hashlib.sha256(json.dumps([row.get(k) for k in BINDING]).encode()).hexdigest()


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
        # Keep v1 registration baselines and all existing tombstones intact.
        db.execute('CREATE TABLE IF NOT EXISTS registration_history('
                   'property_id INTEGER, stay TEXT, reservation TEXT, binding TEXT, peak INTEGER, '
                   'complete INTEGER, PRIMARY KEY(property_id,stay))')
        db.execute('CREATE TABLE IF NOT EXISTS registration_reviews('
                   'event_id INTEGER PRIMARY KEY, property_id INTEGER, stay TEXT, reservation TEXT, '
                   'purpose TEXT, target INTEGER, observed_at REAL, binding TEXT, '
                   'UNIQUE(property_id,stay,reservation,purpose))')
        db.execute('CREATE TABLE IF NOT EXISTS headcount_writes('
                   'event_id INTEGER PRIMARY KEY, reply TEXT UNIQUE, state TEXT NOT NULL)')
        db.execute('CREATE TABLE IF NOT EXISTS confirmed_totals(event_id INTEGER PRIMARY KEY, binding TEXT NOT NULL)')
        db.execute('CREATE TABLE IF NOT EXISTS chat_receipts(k TEXT PRIMARY KEY, stamp REAL NOT NULL)')
        db.execute('CREATE TABLE IF NOT EXISTS routing_alerts(k TEXT PRIMARY KEY)')
        db.execute('CREATE TABLE IF NOT EXISTS recheck(id INTEGER PRIMARY KEY, due REAL)')
        db.execute('CREATE TABLE IF NOT EXISTS closed_stays(k TEXT PRIMARY KEY)')
        db.execute('CREATE TABLE IF NOT EXISTS stay_tasks(k TEXT, kind TEXT, due INTEGER, PRIMARY KEY(k,kind))')
        return db

    @staticmethod
    def stay_key(pid, reservation, stay):
        if type(pid) is not int or pid <= 0 or not all(isinstance(v,str) and v.strip() for v in (reservation,stay)):
            raise ValueError()
        return hashlib.sha256(json.dumps([pid,reservation,stay]).encode()).hexdigest()

    def schedule_stay(self, pid, reservation, stay, kind, due):
        if kind not in ('luggage','lock_window','registration_reminder','completion','headcount') or type(due) is not int:
            raise ValueError()
        key = self.stay_key(pid,reservation,stay)
        with closing(self.connect()) as db, db:
            db.execute('BEGIN IMMEDIATE')
            if db.execute('SELECT 1 FROM closed_stays WHERE k=?',(key,)).fetchone():
                return False
            db.execute('INSERT OR REPLACE INTO stay_tasks VALUES (?,?,?)',(key,kind,due))
            return True

    def due_stays(self, now):
        with closing(self.connect()) as db:
            return db.execute('SELECT k,kind,due FROM stay_tasks WHERE due<=? ORDER BY due,k,kind',(now,)).fetchall()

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

    def compare_registration(self, event_id, verified, review, *, now=None, confirm_total=None):
        """Single consumer: compare a fresh verified Hostex projection, never send."""
        with closing(self.connect()) as db, db:
            if type(event_id) is not int:
                raise ValueError()
            row = db.execute('SELECT payload FROM queue WHERE id=?', (event_id,)).fetchone()
            if not row or not row[0]:
                raise ValueError()
            event = json.loads(row[0])
            validate(event)
            now = time.time() if now is None else now
            if event['type'] != 'reservation_updated':
                return False
            paired = isinstance(verified, tuple) and len(verified) == 2
            if paired:
                verified, other = verified
                if other is verified or other != verified or not consistent(event, other):
                    return False
            if not consistent(event, verified):
                return False
            key = verified['property_id'], event['stay_code']
            reservation = event['reservation_code']
            counts = verified['registration_progress']
            n = int(counts.split('/')[0])
            binding = stay_binding(verified, now)
            if (paired or any(k in verified for k in BINDING[3:])) and not binding:
                return False
            previous = db.execute('SELECT counts, peak, reservation, binding FROM registration '
                                  'LEFT JOIN registration_history USING(property_id,stay) '
                                  'WHERE property_id=? AND stay=?', key).fetchone()
            before = int(previous[0].split('/')[0]) if previous else None
            peak = max(before or 0, previous[1] or 0) if previous else 0
            if previous and (previous[2] not in (None, reservation) or (previous[3] and not binding)):
                return False
            if before is not None and n < before:
                if not paired or binding != previous[3]:
                    return False  # A single, stale or mismatched read cannot undo completion.
            elif (paired and n == before == peak and n == verified.get('number_of_guests')
                  and verified['registration_status'] == 'complete' and binding != previous[3]
                  and db.execute("""SELECT 1 FROM registration_reviews r JOIN headcount_writes w USING(event_id)
                         JOIN confirmed_totals a USING(event_id) WHERE r.property_id=? AND r.stay=?
                         AND r.reservation=? AND r.binding=? AND r.target=? AND r.purpose='cnt:'
                         AND w.state='verified' AND a.binding=?""", (*key, reservation, previous[3], n, binding)).fetchone()):
                # Enqueue review, not a message. Idempotent external ledger required.
                if review(event_id, *key, previous[0], counts) is not True:
                    return False
                db.execute('INSERT INTO registration_reviews VALUES (?,?,?,?,?,?,?,?)',
                           (event_id, *key, reservation, 'reg:', n, now, binding))
            elif n == before:
                db.execute('INSERT OR IGNORE INTO recheck VALUES (?,?)', (event_id, now + 60))
                if now < db.execute('SELECT due FROM recheck WHERE id=?', (event_id,)).fetchone()[0]:
                    return False
            elif previous and n > peak:
                if previous[3] and previous[3] != binding:
                    return False
                purpose = 'progress:' + str(n)
                ordered = verified.get('number_of_guests')
                if ordered and verified['registration_status'] == 'complete' and ordered != n:
                    # n/n is the submitted total, not an order amendment. Create
                    # a single question for the authorized AI, never a send.
                    purpose = 'cnt:'
                    if not paired or not confirm_total or not previous[3]:
                        return False
                    if db.execute('SELECT 1 FROM registration_reviews WHERE property_id=? AND stay=? '
                                  'AND reservation=? AND purpose=?', (*key, reservation, purpose)).fetchone():
                        return False  # A different later submission needs human review.
                    if confirm_total(event_id, key[0], reservation, key[1], ordered, n) is not True:
                        return False
                elif review(event_id, *key, previous[0], counts) is not True:
                    return False
                db.execute('INSERT INTO registration_reviews VALUES (?,?,?,?,?,?,?,?)',
                           (event_id, *key, reservation, purpose, n, now, binding))
            complete = verified['registration_status'] == 'complete' and (before is None or n >= before)
            db.execute('INSERT OR REPLACE INTO registration_history VALUES (?,?,?,?,?,?)',
                       (*key, reservation, binding, max(peak, n), int(complete)))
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