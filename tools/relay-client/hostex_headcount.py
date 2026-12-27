"""Optional, separately authorized Hostex consumer. Never loaded by the TXT poller."""
import hashlib
import unicodedata
import http.client
import json
import re
import time
from contextlib import closing
from copy import deepcopy
from datetime import datetime
from urllib.parse import quote, urlencode

from relay_client import BINDING, consistent, parse_json, stay_binding

FIELDS = ('registration_link', 'registration_status', 'registration_progress', 'registration_remaining')


class Hold(Exception):
    """Incomplete evidence or uncertain outcome. Do not send or blindly retry."""


def segment(value):
    if not isinstance(value, str) or not re.fullmatch(r'[A-Za-z0-9_:-][A-Za-z0-9_.:-]{0,127}', value):
        raise Hold()
    return quote(value, safe='')


class HostexHeadcount:
    def __init__(self, queue, token, *, enabled=False, hostex_only_channels=()):
        if not isinstance(token, str) or not re.fullmatch('[!-~]{1,4096}', token):
            raise Hold()
        self.queue = queue
        self._token = token
        self.enabled = enabled is True
        if not isinstance(hostex_only_channels, (set, frozenset, list, tuple)):
            raise Hold()
        self.channels = frozenset(hostex_only_channels)

    def _request(self, path, *, target=None):
        headers = {'Hostex-Access-Token': self._token, 'Accept': 'application/json', 'Cache-Control': 'no-cache'}
        try:
            with closing(http.client.HTTPSConnection('api.hostex.io', timeout=10)) as conn:
                if target is None:
                    conn.request('GET', '/v3/' + path, headers=headers)
                else:
                    if not self.enabled or type(target) is not int or not 1 <= target <= 10:
                        raise Hold()
                    headers['Content-Type'] = 'application/json'
                    conn.request('PATCH', '/v3/reservations/' + segment(path), headers=headers,
                                 body=json.dumps({'number_of_guests': target}).encode('ascii'))
                response = conn.getresponse()
                if response.status != 200:
                    raise Hold()
                body = response.read(1048577)
                if len(body) > 1048576:
                    raise Hold()
                reply = parse_json(body.decode('utf-8'))
        except (OSError, http.client.HTTPException, ValueError):
            raise Hold() from None
        if (not isinstance(reply, dict) or type(reply.get('error_code')) is not int
                or reply['error_code'] != 200 or (target is None and not isinstance(reply.get('data'), dict))):
            raise Hold()
        return reply.get('data')  # A successful basic-info update need not include data.

    def read(self, reservation, stay, property_id):
        """Return two matching projections, never a raw response or a partial match."""
        return self._snapshot(reservation, stay, property_id)[0]

    def _pending(self, event, kind):
        if (not isinstance(event, dict) or event.get('type') != kind or type(event.get('id')) is not int
                or event not in self.queue.pending()):
            raise Hold()

    def route_order(self, event, property_id, review, confirm_total, alert, *, retire_stay=None):
        """Use an authorized property mapping. Callbacks must be durable and idempotent."""
        self._pending(event, 'reservation_updated')
        order = self._order(event['reservation_code'], event['stay_code'], property_id)
        key = hashlib.sha256(json.dumps([property_id, event['reservation_code'], event['stay_code']]).encode()).hexdigest()
        status = order.get('status')
        with closing(self.queue.connect()) as db, db:
            if status not in ('accepted', 'cancelled'):
                if not db.execute('SELECT 1 FROM routing_alerts WHERE k=?', (key,)).fetchone():
                    day = order.get('check_in_date')
                    if not isinstance(day, str) or not re.fullmatch('[0-9]{4}-[0-9]{2}-[0-9]{2}', day):
                        day = ''
                    if alert(property_id, day) is not True:
                        return False
                    db.execute('INSERT OR IGNORE INTO routing_alerts VALUES (?)', (key,))
            else:
                db.execute('DELETE FROM routing_alerts WHERE k=?', (key,))
            if status != 'accepted':
                db.execute('UPDATE registration_history SET complete=0 WHERE property_id=? AND stay=? AND reservation=?',
                           (property_id,event['stay_code'],event['reservation_code']))
            if status == 'cancelled':
                db.execute('INSERT OR IGNORE INTO closed_stays VALUES (?)',(key,))
                db.execute('UPDATE stay_tasks SET due=NULL WHERE k=?',(key,))
        if status == 'cancelled' and retire_stay is not None:
            if retire_stay(property_id,event['reservation_code'],event['stay_code']) is not True:
                return False
        if status == 'accepted':
            pair, _ = self._fields(order)
            return self.queue.compare_registration(event['id'], pair, review, confirm_total=confirm_total)
        self.queue.done(event['id'])
        return True

    def route_message(self, event, property_id, wake):
        """Wake a trusted inbox, not a sender. Never fetch registration fields for chat."""
        self._pending(event, 'message_created')
        cid, mid = event['conversation_id'], event['message_id']
        thread = self._request('conversations/' + segment(cid) + '?offset=0&limit=50')
        messages = thread.get('messages')
        if (thread.get('id') != cid or not isinstance(messages, list) or not 0 < len(messages) < 50
                or not all(isinstance(m,dict) for m in messages)):
            raise Hold()
        found = [m for m in messages if m.get('id') == mid]
        if len(found) != 1:
            raise Hold()
        msg = found[0]
        if msg.get('sender_role') == 'host':
            self.queue.done(event['id'])
            return True
        if msg.get('sender_role') != 'guest' or not 0 <= time.time() - message_time(msg) < 86400:
            raise Hold()
        activities = thread.get('activities')
        if not isinstance(activities,list) or not all(isinstance(a,dict) for a in activities):
            raise Hold()
        bookings = [a for a in activities if a.get('activity_type') == 'reservation']
        if not bookings and activities and all(a.get('activity_type') == 'inquiry'
                and (a.get('property') or {}).get('id') == property_id for a in activities):
            if type(property_id) is not int or property_id <= 0 or not (thread.get('guest') or {}).get('name'):
                raise Hold()
            return self._wake_once(event, wake, 'inquiry')
        if len(bookings) != 1 or (bookings[0].get('property') or {}).get('id') != property_id:
            raise Hold()
        booking = bookings[0]
        order = self._order(booking.get('reservation_code'), None, property_id, cid)
        if (not order.get('guest_name') or order['guest_name'] != (thread.get('guest') or {}).get('name')
                or not all(order.get(k) and order[k] == booking.get(k) for k in ('check_in_date','check_out_date'))):
            raise Hold()
        status = order.get('status')
        return self._wake_once(event, wake, status)

    def _wake_once(self, event, wake, status):
        cid, mid = event['conversation_id'], event['message_id']
        receipt = hashlib.sha256(json.dumps([cid,mid]).encode()).hexdigest()
        with closing(self.queue.connect()) as db, db:
            if not db.execute('SELECT 1 FROM chat_receipts WHERE k=?',(receipt,)).fetchone():
                if wake(cid,mid,status if status in ('accepted','cancelled','inquiry') else 'manual') is not True:
                    return False
                db.execute('DELETE FROM chat_receipts WHERE stamp<?',(time.time()-7*86400,))
                db.execute('INSERT OR IGNORE INTO chat_receipts VALUES (?,?)',(receipt,time.time()))
        self.queue.done(event['id'])
        return True

    def _order(self, reservation, stay, property_id, cid=None):
        if stay is not None:
            segment(stay)
        segment(reservation)
        if type(property_id) is not int or property_id < 1:
            raise Hold()
        page = self._request('reservations?' + urlencode({'reservation_code': reservation, 'limit': 100}))
        rows = page.get('reservations')
        # The endpoint allows multiple stays per reservation. Never infer
        # uniqueness from an incomplete page, or use the first stay by default.
        if (not isinstance(rows, list) or len(rows) >= 100 or page.get('total', len(rows)) != len(rows)
                or not all(isinstance(row, dict) for row in rows)):
            raise Hold()
        found = [row for row in rows if row.get('reservation_code') == reservation and (row.get('stay_code') == stay if stay is not None else row.get('conversation_id') == cid)]
        if len(found) != 1 or found[0].get('property_id') != property_id:
            raise Hold()
        return found[0]

    def _snapshot(self, reservation, stay, property_id):
        return self._fields(self._order(reservation, stay, property_id))

    def _fields(self, order):
        if order.get('status') != 'accepted':
            raise Hold()
        path = 'reservations/' + segment(order['stay_code']) + '/custom_fields'
        identity = {k: order.get(k) for k in BINDING if k not in FIELDS}

        def project(data):
            fields = data.get('custom_fields')
            if not isinstance(fields, dict):
                raise Hold()
            return {**identity, **{k: fields.get(k) for k in FIELDS}}

        first, second = project(order), project(self._request(path))
        if first != second or not consistent(identity, first) or not stay_binding(first, time.time()):
            raise Hold()
        # Never persist this response. Compare all unrelated attributes on readback.
        unchanged = {k: v for k, v in order.items() if k not in ('number_of_guests', 'updated_at')}
        return (first, second), unchanged

    @staticmethod
    def _candidate(db, event_id, approved):
        row = db.execute("""SELECT r.target, r.observed_at, r.binding, counts FROM registration_reviews r
            JOIN registration_history h USING(property_id,stay,reservation,binding)
            JOIN registration USING(property_id,stay)
            LEFT JOIN headcount_writes w ON w.event_id=r.event_id
            WHERE r.event_id=? AND r.purpose='cnt:' AND h.complete=1 AND w.event_id IS NULL""",
                         (event_id,)).fetchone()
        if (not row or not row[2] or row[2] != stay_binding(approved, time.time())
                or row[3] != approved.get('registration_progress') or row[3] != f'{row[0]}/{row[0]}'
                or not 1 <= row[0] <= 10 or row[0] == approved['number_of_guests']
                or approved.get('registration_status') != 'complete' or approved.get('registration_remaining') != '0'):
            raise Hold()
        return row[0], row[1]

    def update(self, event_id, approved, *, human_authorized=False, confirm_guest=None, site_resynced=None):
        """One independently approved edit. A review task is NOT authority to write."""
        if (not self.enabled or human_authorized is not True or type(event_id) is not int
                or not isinstance(approved, dict) or not callable(confirm_guest) or not callable(site_resynced)
                or not all(isinstance(approved.get(k), str) and approved[k].strip()
                           for k in ('guest_name', 'channel_type', 'channel_id', 'conversation_id'))
                or approved['channel_type'] not in self.channels):
            raise Hold()
        approved = dict(approved)
        with closing(self.queue.connect()) as db:
            target, observed = self._candidate(db, event_id, approved)
        thread = self._request('conversations/' + segment(approved['conversation_id']))
        proof = confirm_guest(deepcopy(thread), dict(approved))
        reply = confirmation(thread, approved, proof, observed, target)
        stay = approved['stay_code']
        key = approved['reservation_code'], stay, approved['property_id']
        (current, _), original = self._snapshot(*key)
        if current != approved:
            raise Hold()
        # Commit a single-use reservation BEFORE I/O. A crash, timeout or
        # contradictory readback cannot authorize replay, even after restart.
        with closing(self.queue.connect()) as db, db:
            db.execute('BEGIN IMMEDIATE')
            if (self._candidate(db, event_id, approved) != (target, observed)
                    or time.time() - proof['timestamp'] > 900
                    or not db.execute("INSERT OR IGNORE INTO headcount_writes VALUES (?,?,'pending')",
                                      (event_id, reply)).rowcount):
                raise Hold()
        self._request(stay, target=target)
        (after, _), readback = self._snapshot(*key)
        if after != dict(approved, number_of_guests=target) or original != readback:
            raise Hold()
        state = 'verified' if site_resynced(event_id, after) is True else 'awaiting_site_sync'
        with closing(self.queue.connect()) as db, db:
            if state == 'verified':
                db.execute('INSERT INTO confirmed_totals VALUES (?,?)', (event_id, stay_binding(after, time.time())))
            db.execute('UPDATE headcount_writes SET state=? WHERE event_id=?', (state, event_id))
        return state


CANCELLED_REPLIES={
 'hours':('通常入住时间为当地时间{arrival}起，退房时间为{departure}前。原订单已取消，以上仅供参考。','一般入住時間為當地時間{arrival}起，退房時間為{departure}前。原訂單已取消，以上僅供參考。','通常は當地時間{arrival}からチェックイン、{departure}までにチェックアウトです。元のご予約はキャンセル済みですので、ご参考までにご案内いたします。','Standard check-in starts at {arrival} and check-out is by {departure} local time. This is general information only; the original reservation is cancelled.','일반 체크인은 현지 시간 {arrival}부터, 체크아웃은 {departure}까지입니다. 기존 예약은 취소된 상태이며 참고용 안내입니다.'),
 'rebook':('如需重新预订，请在原预订平台选择日期，查看实时空房并提交新预订。原订单不会自动恢复。','如需重新預訂，請在原預訂平台選擇日期，查看即時空房並提交新預訂。原訂單不會自動恢復。','再予約をご希望の場合は、元の予約サイトで日程と空室をご確認のうえ、新たにご予約ください。元の予約は自動的には復旧しません。','To book again, please select your dates and check availability on the original booking platform. A new reservation is needed; the old one will not be reinstated automatically.','다시 예약하시려면 기존 예약 플랫폼에서 날짜와 잔여 객실을 확인하고 새로 예약해 주세요. 기존 예약은 자동 복구되지 않습니다.'),
 'thanks':('谢谢您的联系，期待下次有机会接待您！','謝謝您的聯絡，期待下次有機會接待您！','ご連絡ありがとうございます。またの機会をお待ちしております。','Thank you for getting in touch. We hope to welcome you another time!','연락해 주셔서 감사합니다. 다음에 모실 수 있기를 바랍니다!')}

def need(condition):
    if not condition:
        raise Hold('availability requires review')


def each_day(rows, dates):
    result = {x['date']:x for x in rows}
    need(len(rows)==len(result) and set(dates)<=set(result))
    return [result[day] for day in dates]


def channel_ok(calendar, dates, available):
    days = each_day(calendar, dates)
    nights = len(days)-1
    for x in days[:-1]:
        need(type(x['inventory']) is int and x['inventory']>=0)
    if not available:
        return any(x['inventory']==0 for x in days[:-1])
    if any(x['inventory']==0 for x in days[:-1]):return False
    first=days[0]['restrictions'];last=days[-1]['restrictions']
    if not first or not last or first.get('closed_on_arrival') is not False or last.get('closed_on_departure') is not False:return False
    if type(first.get('min_stay_on_arrival')) is not int or type(first.get('max_stay_on_arrival')) is not int:return False
    for i,x in enumerate(days[:-1]):
        rules=x['restrictions']
        if not rules:return False
        if any(rules.get(k) not in (None,'',0) for k in ('min_advance_reservation','max_advance_reservation')):return False
        for suffix in (('through','on_arrival') if i==0 else ('through',)):
            for bound in ('min','max','exact'):
                val=rules.get(f'{bound}_stay_{suffix}',0)
                if type(val) is not int or val<0:return False
                if val and not {'min':nights>=val,'max':nights<=val,'exact':nights==val}[bound]:return False
    return True


def window_check(api,pid,channel,listing_id,arrival,departure,*,timezone='Asia/Tokyo'):
    import datetime as dt
    from zoneinfo import ZoneInfo
    start=dt.date.fromisoformat(arrival);stop=dt.date.fromisoformat(departure)
    need(str(start)==arrival and str(stop)==departure and start>dt.datetime.now(ZoneInfo(timezone)).date() and 1<=(stop-start).days<=27)
    dates=[(start+dt.timedelta(days=i)).isoformat() for i in range((stop-start).days+1)]
    window=dict(start_date=dates[0],end_date=dates[-1])
    link=lambda x:(x['channel_type'],x['listing_id'])
    p,=[p for p in api('properties')['properties'] if p['id']==pid]
    on={link(x) for x in api('listings')['listings'] if x['shelf_status']=='on'}
    if channel=='hostex_direct':
        keys={link(x) for x in p['channels'] if x['channel_type']!='hostex_direct' and link(x) in on}
    else:
        keys={link(x) for x in p['channels'] if link(x)==(channel,listing_id) and link(x) in on}
    need(keys)
    links=[dict(channel_type=c,listing_id=i) for c,i in sorted(keys)]
    cal=api('listings/calendar',dict(listings=links,**window))['listings']
    need(len(cal)==len(keys) and {link(x) for x in cal}==keys)
    occupied=False
    for off in range(0,1000,100):
        rows=api('reservations',start_check_in_date=(start-dt.timedelta(days=27)).isoformat(),end_check_in_date=dates[-2],offset=off,limit=100)['reservations']
        for x in rows:
            if x['property_id']!=pid or x['status']=='cancelled':continue
            if x['check_in_date']<dates[-1] and x['check_out_date']>dates[0]:
                need(x['status']=='accepted');occupied=True
        if len(rows)<100:break
    else:need(False)
    p,=api('availabilities',property_ids=str(pid),**window)['properties']
    need(p['id']==pid)
    nights=each_day(p['availabilities'],dates[:-1]);need(all(type(x['available']) is bool for x in nights))
    available=all(x['available'] for x in nights)
    need(not (occupied and available))
    need(all(channel_ok(x['calendar'],dates,available) for x in cal))
    return available,start,stop


def cancelled_draft(topic, language, *, property_id=None, hours=None):
    """Draft only. No authority to send, access a property or restore a booking."""
    languages = ('zh', 'tw', 'ja', 'en', 'ko')
    if topic not in CANCELLED_REPLIES or language not in languages:
        raise Hold()
    draft = CANCELLED_REPLIES[topic][languages.index(language)]
    if topic != 'hours':
        return draft
    if type(property_id) is not int or property_id <= 0 or not isinstance(hours, dict):
        raise Hold()
    pair = hours.get(property_id)
    if not isinstance(pair,(list,tuple)) or len(pair)!=2 or not all(
            isinstance(x,str) and re.fullmatch(r'(?:[01][0-9]|2[0-3]):[0-5][0-9]',x) for x in pair):
        raise Hold()
    return draft.format(arrival=pair[0],departure=pair[1])


def number(text,signatures=()):
    s=unicodedata.normalize('NFKC',text).strip().lower()
    parts=re.split(r'\r?\n\s*\r?\n',s)
    if len(parts)==2 and parts[1] in {unicodedata.normalize('NFKC',v).strip().lower() for v in signatures if v}:
     s=parts[0].strip()
    s=re.sub(r'^(?:你好|您好)[,。! ]+\s*','',s)
    # AI first reviews context. Independently require one unambiguous total.
    s=re.sub(r'^(?:是的|没错|沒錯|对的|對的|对|對|yes|はい|네)[,、。!\s]+','',s)
    s=re.sub(r'[,、\s]+(?:谢谢|謝謝|thanks|thank you|ありがとうございます|감사합니다)[.!。]?$','',s)
    s=re.sub(r'^(?:我们|我們)(?=实际入住|實際入住)','',s)
    s=re.sub(r'[,、 ]+(?:含儿童和婴儿|含兒童和嬰兒|including children and infants|including children\.?)[。.]?$','',s)
    s=re.sub(r'(?:个|個)人','人',s)
    s=re.sub(r'(?<=人)入住[。.!]?$','',s)
    s=re.sub(r'^총\s*','',s)
    s=re.sub(r'^(?:there will be |we will be |we are )','',s)
    s=re.sub(r' of us[.!]?$','',s)
    words='one two three four five six seven eight nine ten'.split()
    s=re.sub(r'^(?:'+'|'.join(words)+r')(?= (?:people|persons?|guests?)\b)',lambda m:str(words.index(m[0])+1),s)
    s=re.sub(r'([一二两兩三四五六七八九十])(?=\s*[人名位])',lambda m:str(dict(zip('一二两兩三四五六七八九十',[1,2,2,2,3,4,5,6,7,8,9,10]))[m[1]]),s)
    s=re.sub(r'^(?:确认一下|確認一下)[,、 ]+','',s)
    s=re.sub(r'^(?:我们|我們)?(?:这次|這次|本次)?(?:实际入住|實際入住)(?:总人数|總人數|人数|人數)?\s*(?:的确|的確|确实|確實|就|一共|总共|總共)?(?:为|為|是|:)?\s*(?=[0-9]+(?:人|位))','',s)
    m=re.fullmatch(r'(?:我们|我們|we are |there are )?(?:共|一共|总共|總共|合計|共计|合计|total:? *)?\s*(10|[1-9])\s*(?:人|位|名|명|guests?|people|persons?|pax)?(?:です|입니다)?[.!。]?',s)
    return int(m[1]) if m else None

def message_time(message):
    try:
        sent = datetime.fromisoformat(message['created_at'].replace('Z', '+00:00'))
        if sent.tzinfo is None:
            raise Hold()
        return int(sent.timestamp())
    except (KeyError, AttributeError, TypeError, ValueError, OverflowError):
        raise Hold() from None


def confirmation(thread, approved, proof, observed, target):
    """Check the trusted responder's decision against the actual question and latest reply."""
    if (not isinstance(proof, dict) or any(proof.get(k) is not True for k in
            ('explicit', 'includes_children', 'latest', 'question_verified', 'final_verified'))
            or any(proof.get(k) != approved[k] for k in ('property_id', 'conversation_id', 'reservation_code', 'stay_code'))
            or type(proof.get('number_of_guests')) is not int or proof['number_of_guests'] != target
            or proof.get('sender') != 'guest' or thread.get('id') != approved['conversation_id']
            or thread.get('channel_type') != approved['channel_type'] or not isinstance(thread.get('guest'), dict)
            or thread['guest'].get('name') != approved['guest_name']):
        raise Hold()
    activities = thread.get('activities')
    messages = thread.get('messages')
    if (not isinstance(activities, list) or not isinstance(messages, list) or len(messages) < 2
            or not all(isinstance(item, dict) for item in activities + messages)):
        raise Hold()
    bookings = [a for a in activities if a.get('activity_type') == 'reservation']
    if (len(bookings) != 1 or not isinstance(bookings[0].get('property'), dict)
            or bookings[0]['property'].get('id') != approved['property_id']
            or any(bookings[0].get(k) != approved[k] for k in ('reservation_code', 'check_in_date', 'check_out_date'))):
        raise Hold()
    question, reply = sorted(messages, key=message_time)[-2:]
    asked, sent = message_time(question), message_time(reply)
    if (not int(observed) <= asked < sent <= time.time() or time.time() - sent > 900
            or proof.get('timestamp') != sent or proof.get('question_at') != asked
            or reply.get('sender_role') != 'guest' or question.get('sender_role') != 'host'
            or question.get('id') != proof.get('question_id') or reply.get('id') != proof.get('message_id')):
        raise Hold()
    for m in (question, reply):
        if (not isinstance(m.get('id'), str) or not m['id'] or m.get('display_type') != 'Text'
                or not isinstance(m.get('content'), str) or not m['content'].strip()
                or sum(item.get('id') == m['id'] for item in messages) != 1):
            raise Hold()
    names = proof.get('names')
    if (proof.get('locked') is not True or not isinstance(names, list) or len(names) != target
            or not all(isinstance(x, str) and x.strip() for x in names)):
        raise Hold()
    normalized = {unicodedata.normalize('NFKC', x).strip().casefold() for x in names}
    if (len(normalized) != target or unicodedata.normalize('NFKC', approved['guest_name']).strip().casefold() not in normalized
            or number(reply['content'], (approved['guest_name'],)) != target):
        raise Hold()
    return hashlib.sha256(json.dumps([thread['id'], reply['id']]).encode()).hexdigest()
