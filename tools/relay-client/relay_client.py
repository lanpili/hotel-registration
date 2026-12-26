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


def validate(e):
    if not isinstance(e, dict) or type(e.get('id')) is not int or e['id'] <= 0:
        raise ValueError()
    if e.get('type') == 'message_created':
        if set(e) == {'type', 'id', 'message_id', 'conversation_id'} and all(
                type(e[k]) in (str, int) and e[k] for k in ('message_id', 'conversation_id')):
            return
    elif e.get('type') == 'registration_changed':
        counts = {'registered', 'expected', 'invitation_id', 'hotel_id'}
        if (set(e) == counts | {'type', 'id', 'stay_code', 'confirmed'}
                and isinstance(e['stay_code'], str)
                and all(type(e[k]) is int for k in counts)
                and (e['confirmed'] is None or type(e['confirmed']) is int)):
            return
    raise ValueError()


class Queue:
    def __init__(self, home):
        self.path = home / 'queue.sqlite3'

    def connect(self):
        db = sqlite3.connect(self.path)
        db.execute('PRAGMA synchronous=FULL')
        db.execute('CREATE TABLE IF NOT EXISTS queue(id TEXT PRIMARY KEY, payload TEXT)')

        return db

    def store(self, events):
        with closing(self.connect()) as db, db:
            inserted = db.executemany(
                'INSERT OR IGNORE INTO queue VALUES (?, ?)',
                ((str(e['id']), json.dumps(e)) for e in events)).rowcount
        if inserted:
            try:
                self.path.with_name('wake').touch(mode=0o600)
            except OSError:
                print('Wake signal unavailable; check pending.', file=sys.stderr)

    def pending(self):
        with closing(self.connect()) as db:
            return [json.loads(row[0]) for row in db.execute(
                'SELECT payload FROM queue WHERE payload IS NOT NULL ORDER BY rowid')]

    def done(self, key):
        with closing(self.connect()) as db, db:
            if not db.execute('UPDATE queue SET payload=NULL WHERE id=?', (key,)).rowcount:
                raise ValueError()


class Poller:
    def __init__(self, queue, api):
        self.queue = queue
        self.api = api

        self.previous = None
        self.due = 0

    def tick(self, now):
        try:
            marker = self.api.marker()
        except FileNotFoundError:
            if now >= self.due:
                self.fetch(now, None)
            raise
        if marker == self.previous and now < self.due:
            return
        self.fetch(now, marker)

    def fetch(self, now, marker):
        self.due = now  # retry even if an intermediate marker is lost
        events = self.api.events()
        if not isinstance(events, list):
            raise ValueError()
        for event in events:
            validate(event)
        if events:
            self.queue.store(events)
            self.api.ack([e['id'] for e in events])
        self.previous = marker
        self.due = now if events else now + 300


def private(path, directory=False):
    info = path.lstat()
    kind = stat.S_ISDIR if directory else stat.S_ISREG
    if not kind(info.st_mode) or info.st_mode & 0o077 or info.st_uid != os.getuid():
        raise PermissionError()


class Failure(Exception):
    def __init__(self, retry=None):
        self.retry = int(retry) if isinstance(retry, str) and re.fullmatch('[0-9]{1,8}', retry) else 0


class Relay:
    def __init__(self, path):
        private(path)
        config = json.loads(path.read_text(encoding='utf-8'))
        if set(config) != {'api', 'marker', 'relay_token'}:
            raise ValueError()
        url = urlsplit(config['api'])
        self.token = config['relay_token']
        marker = config['marker']
        suffix = '/api/v1/registrations.php'
        nested = url.path.endswith(suffix) and url.query == 'route=relay'
        legacy = url.path.endswith('/relay_api.php') and not url.query
        if (url.scheme != 'https' or not url.hostname or url.username is not None
                or url.fragment or not (nested or legacy) or url.path.startswith('//')
                or not re.fullmatch(r'[A-Za-z0-9_.-]+', marker)
                or marker in ('.', '..') or '.php' in marker.lower()
                or not re.fullmatch(r'[A-Za-z0-9._~+/=-]{16,512}', self.token)):
            raise ValueError()
        self.host, self.port = url.hostname, url.port
        self.endpoint = url.path + ('?route=relay' if nested else '')
        base = url.path[:-len(suffix)] if nested else url.path.rsplit('/', 1)[0]
        self.static = base + '/' + marker

    def request(self, static=False, body=None):
        headers = {'Cache-Control': 'no-cache'}
        if not static:
            headers['Authorization'] = 'Bearer ' + self.token
        if body is not None:
            headers['Content-Type'] = 'application/json'
        with closing(http.client.HTTPSConnection(self.host, self.port, timeout=10)) as conn:
            conn.request('POST' if body else 'GET', self.static if static else self.endpoint,
                         headers=headers, body=body)
            response = conn.getresponse()
            status = response.status
            if static and status == 404:
                raise FileNotFoundError()
            if status != 200:
                raise Failure(response.getheader('Retry-After'))
            limit = 4096 if static else 1048576
            data = response.read(limit + 1)
            if not data or len(data) > limit:
                raise Failure()
            return data if static else json.loads(data)

    def marker(self):
        return self.request(static=True)

    def events(self):
        return self.request()['events']

    def ack(self, ids):
        if type(self.request(body=json.dumps({'ack': ids}))['acked']) is not int:
            raise Failure()


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    parser.add_argument('--home', type=Path, default=Path.home() / '.hotel-relay')
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('run')
    commands.add_parser('pending')
    commands.add_parser('done').add_argument('id', type=int)
    args = parser.parse_args()
    private(args.home, True)
    queue = Queue(args.home)
    if args.command == 'pending':
        print(json.dumps(queue.pending()))
    elif args.command == 'done':
        queue.done(args.id)
    else:
        poll = Poller(queue, Relay(args.home / 'config.json'))
        delay = 15
        while True:
            try:
                poll.tick(time.monotonic())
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
