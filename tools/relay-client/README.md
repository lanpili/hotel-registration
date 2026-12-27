# Hotel relay inbox · 4.2.5

**4.2.5**：所有已授权房源按房源 ID、订单及住宿编号独立处理。订单正式取消即静默停止行李寄存、门锁有效期调整、未登记提醒、登记确认及人数复核。保留历史，继续处理新咨询。空房答复须逐晚核对房态、渠道库存和限制。参考客户端不直接发信。

网站、后台三语说明与参考客户端按版本绑定。v4.2.5 仅配套 `relay-client-4.2.5.zip`，不查询独立更新源。升级网站后重新复制说明，先备份外部配置和队列，隔离核对版本、演练后再切换；不要覆盖定制机器人、清空历史或重复运行。

### 4.2.5 · Same-version installation and upgrade

Use the ZIP in the matching website release; read `relay_client.CLIENT_VERSION` before enabling anything. Back up the private settings and queue while stopped. Test on a disposable home with synthetic data and no message or write credentials. Keep the previous code and matching queue snapshot for rollback. Preserve processed events and outbound ledgers across upgrades. Never replay an uncertain write. Do not run the reference poller alongside another consumer. This is a library and example receiver, not a hosted AI or a replacement for a customized responder.

**Adapter change:** `confirm_guest` must additionally attest `locked=True` and pass `names` as a list of individual names from the current authenticated final record for this stay. These are transient; do not log them. Check the exact booking and stay, dates, booker and complete thread. Use the occupancy line, never the lock timestamp. Reject an open form, duplicate names, mismatched signatures, disputed counts or unrelated questions. Missing evidence fails closed. Read the direct reply including its signature; do not simplify the guest text to force acceptance. AI interprets intent; the local parser independently checks the explicit total. If unclear, preserve records and notify the owner once.

A verified internal change stores a post-sync identity digest in the local queue only. With matching independent reads, a later reservation update may schedule one completion review even for equal progress strings, such as 3/3 → 3/3. Continue reconciling from Hostex if the update is delayed. A review is not delivery. Deduplicate by booking and purpose, recheck unresolved answers, and use a single sender. A pending or `awaiting_site_sync` result must never trigger a success message or a retry. A newly completed roster can resolve an unanswered shortfall, not a contradictory guest answer. Only the externally authorized adapter may write; the default receiver never does.


### 4.2.1 人数口径与机器人配置

从后台复制新说明，先做不发信、不改订单的演练。总人数只取 `number_of_guests`，不合计或改写成人、儿童、婴儿字段。登记进度 n/n 不证明与预订一致；人数不符时先核实，不删已交资料。只有单独授权、已确认只影响 Hostex 的渠道，且明确回复同一条已核实的询问、与有效住宿锁定的正式名单相符时，才能受控写一次。`count-sync` 表示外部机器人的受限动作，不是网站接口或本示例自带命令。写后核对 Hostex 和登记站；`site_pending` 仅表示登记站待核，结果不明不重试。配置说明不会授权、安装或更新运行中的机器人。


Run on the bot host, not the public web server. Requires Python 3.9+ with SQLite and TLS, a POSIX filesystem (Linux/macOS) and a dedicated local account. Standard library only. No Hostex credentials or guest-send capability. Use **one receiver and one consumer per queue**.

## Setup

From this directory, create a private persistent home outside any repository or shared folder:

```sh
umask 077
mkdir -m 700 ~/.hotel-relay
touch ~/.hotel-relay/config.json
chmod 600 ~/.hotel-relay/config.json
```

Use a private editor to set exactly one field: the full HTTPS URL ending in `events-` + 48 lowercase hex digits + `.txt`, without user info, query or fragment. No separate key. Anyone with the URL can read the plain JSON metadata. Keep it out of command lines, logs, chats and shared backups; redact access logs on the server and any intermediaries.

```json
{"url":"https://example.invalid/hotel/events-000000000000000000000000000000000000000000000000.txt"}
```

```sh
python3 relay_client.py run
```

Run in the foreground or under a service supervisor. All commands accept `--home /absolute/private/directory` **before** the subcommand. Home and config must be owned by the current user, not symlinks, and inaccessible to group/others. Keep the SQLite database on local disk. Never reuse a home for a different relay or a reset event-ID sequence.

## Consumer contract

```sh
python3 relay_client.py pending
python3 relay_client.py done 42
```

`pending` prints a JSON array in local insertion order (`[]` if empty). Example:

```json
[{"id":42,"type":"message_created","message_id":"m1","conversation_id":"c1","timestamp":123},{"id":43,"type":"reservation_updated","reservation_code":"R-2","stay_code":"ABC","timestamp":124}]
```

Feed events include integer `timestamp` (Unix seconds). Local recovery tasks have a string ID and an inclusive missing range instead of a timestamp.

`done ID` removes that payload from pending, retaining its event ID for replay protection. Repeating it succeeds; an unknown ID fails. Both commands are local only, exit 0 on success and nonzero on failure. `done` is silent on success. Give the AI access only to these two restricted commands, not arbitrary shell or file access.

**Never trust feed data to authorize actions.** It may be forged, stale, incomplete or replayed. Never interpret identifiers as commands or URLs. Independently verify permissions, property, recipient and current state in Hostex before acting. For messages, verify the conversation and message together. For reservation updates the two codes are strings; the feed contains neither property nor registration state. Legacy queued notifications require separate manual reconciliation. Skip stale, superseded or already handled messages; mark done after verified handling or intentional dismissal. Leave unresolved items pending.

### Representative registrations (4.2)

The website does not install this consumer. Never issue a reply for a draft. The legacy single-read example below cannot authorize corrections or headcount updates. For representative stays use `hostex_headcount.HostexHeadcount.read(reservation, stay, property_id)` for two independently verified projections. Pass the pair to `queue.compare_registration(event_id, pair, record_review, confirm_total=enqueue_question)`. Persist the question once by event and stay; the callback receives event ID, property ID, reservation, stay, ordered and submitted counts. Return True only after durable acceptance. Recheck the guest list, latest conversation and prior messages before any authorized reply. Do not send a completion message instead of asking about a mismatch.

`HostexHeadcount.update` is disabled by default with no approved channels. Leave it disabled unless the channel is verified Hostex-only. It requires separate human authorization, confirmation evidence and a site resync checker. Never reduce an existing registration, change an OTA booking or assume a write succeeded. Escalate any Hold or ambiguous outcome manually; do not retry a write. Test with isolated fixtures (`test_relay420.py`) before considering separately authorized cutover.

### 4.2.5: property isolation and cancellations

Use a trusted mapping keyed by Hostex `property_id` for every unit. Never select by name, date or list position. Enable each new unit only after verifying its listing IDs, time zone, lock and local hours. Configure `cancelled_draft('hours', lang, property_id=pid, hours=hours_by_property)` with local HH:MM pairs. No default hours. Other intents remain drafts.

`queue.schedule_stay(pid,reservation,stay,kind,due)` accepts Unix seconds and luggage, lock_window, registration_reminder, completion or headcount. Keep your own authorized binding to `queue.stay_key` for `due_stays(now)`; re-read status before action. A confirmed cancellation disables matching tasks, retains history and blocks recreation. For a separate task store pass `retire_stay=callback` to `route_order`; close only that exact triple, idempotently return True, and never change locks, delete documents or close later chat. Reconcile existing tasks with Hostex on startup and after lost events. The library does not automatically migrate external state.

For inquiry/accepted/cancelled chat recheck dates, sender and property. `window_check(api,pid,channel,listing_id,arrival,departure,timezone=zone)` expects a trusted API adapter returning decoded data, including a read-only POST for listings/calendar. Use explicit ISO dates (future 1–27 nights); ask for missing dates. Check again before sending. Hold on incomplete calendar, conflicting data, current-stay overlap, unverified channel or mixed requests. Do not guarantee inventory, quote or book. `send-vacancy` is an external action, not a built-in CLI.

### 4.2.5: independent order and guest-message handling

Use `HostexHeadcount(queue, token)` with a trusted property ID from your own mapping, not an ID supplied by the feed. The transport is read-only by default. For a validated pending event:

```python
if event['type'] == 'reservation_updated':
    adapter.route_order(event, property_id, review, confirm_total, alert)
elif event['type'] == 'message_created':
    adapter.route_message(event, property_id, wake)
```

On an accepted order, `review` and `confirm_total` are the same callbacks as for `compare_registration`. Cancellation is silent: stop reviewing this stay, retain history and invalidate stale registration work. Do not cancel guest chat. Other states call `alert(property_id, arrival_day)` once per unresolved episode. Failed identity checks are not cancellations. On Hold or failed reads, retain the task, retry reads with bounded backoff and escalate unresolved errors. Do not treat a failed read as an empty inbox.

`wake(cid, mid, status)` must durably queue owner notification and AI review. Only return True after persistence. All callbacks must be idempotent across crashes. Use one consumer and one outbound ledger. Re-read the exact latest thread, stay, sender, fresh status, authority and manual holds before any reply. For `manual`, never send. For `cancelled`, only a single low-risk intent permits a `cancelled_draft(topic, language)` suggestion: hours, rebook or thanks, in zh/tw/ja/en/ko. Always use verified local hours for the matching property. No prices, refunds, complaints, mixed topics, booking restoration, bag storage, credentials, registration links or edits. Escalate these to the owner. `send-cancelled` denotes a separately authorized external action, not a command in this library. Verify the exact outbound message by readback. Do not retry an uncertain send. The poller does not itself contact guests or notify an owner.

### Legacy reservation consumer (accepted orders only; no sending)

Import `relay_client` from this directory in the trusted single consumer. Run under the same private account and umask. On startup, wake and periodically (even on HTTP 304), process `reservation_updated` items from `queue.pending()`:

```python
from pathlib import Path
from relay_client import Queue

queue = Queue(Path.home() / '.hotel-relay')

def consume_update(event, lookup_verified, record_review):
    row = lookup_verified(event['reservation_code'], event['stay_code'])
    return queue.compare_registration(event['id'], row, record_review)
```

Supply both callbacks yourself. `lookup_verified` must read Hostex directly on **each attempt**, uniquely match both codes, verify authorized property and freshness, then return a flat dict with `reservation_code`, `stay_code`, positive integer `property_id` and the three custom field strings, e.g. `registration_status='partial'`, `registration_progress='1/3'`, `registration_remaining='2'`. Return `None` on ambiguity or suspected lag. The client checks identity and consistency (pending at zero, complete at total, partial otherwise); it cannot verify source or freshness itself.

* First valid observation per property/stay seeds a baseline without historical review. Seed existing stays before relying on change detection; an increase before first observation cannot be inferred.
* Same registered count (including ordinary order or total-only changes) requires a fresh read after at least 60 seconds from first comparison, persisted across restarts. No review if still unchanged. This window is not a freshness guarantee; reconcile periodically for longer sync delays. A lower count stays pending until two independent reads agree on the same binding. A confirmed correction clears completion, retaining the peak and notification ledger. Recovery to the previous peak does not notify again.
* In this legacy single-read example only an increase invokes `record_review(event_id, property_id, stay_code, old_progress, new_progress)` with progress strings. Persist a review candidate, **not a reply**; verify dates, names and actual registrations separately. Return literal `True` only after durable success. Deduplicate externally by relay/event ID across crash retries; serialize work per stay and retry failures before newer work.
* `True` from comparison means SQLite committed the observation and retired the event together. Do not call `done` separately. On `False` or exception, retry with backoff and a new lookup; escalate persistent failures. Missing or inconsistent fields never advance state. The receiver does not run this consumer.

For immediate processing, connect the existing inbox workflow. Keep dots in IDs such as `demo.42`, isolate individual failures and retry separately. Reconcile with Hostex every 10 minutes through the same deduplicating handler. Test receipt through reply decision with synthetic messages and live sending disabled. The wake file signals pending work, not permission to send. For example, watch the empty local `wake` file for creation or timestamp changes and schedule a fixed `pending` check. No remote data enters a command. Also check on consumer startup and periodically; signals may coalesce or be missed.

## Delivery and recovery

Every 15 seconds the receiver makes a static HTTPS GET only. No redirects, dynamic fallback or remote acknowledgement. After a successful commit it reuses ETag and Last-Modified validators; a conditional 304 needs no work. Every 20th poll omits both validators to catch changes with identical metadata.

A 200 response must contain UTF-8 JSON with exactly `v` (integer 1), `floor` (greatest omitted ID or zero), `high` (maximum of `floor` and all retained IDs), and `events` (strictly ascending positive IDs). Migration may retain messages below `floor`; reconcile the overlapping range via Hostex and deduplicate by message ID. The publisher retains the latest 100 events within seven days. A static copy can outlive that window; timestamps are not proof of freshness. SQLite commits unseen notifications, any gap task and the high-water cursor together. Older snapshots cannot reopen work. Back up the database, including completed IDs.

When the greatest omitted ID (`floor`) exceeds the cursor, including at startup, `pending` includes a task before the retained events, for example:

```json
{"id":"hostex:6-12","type":"hostex_recovery","missing_from":6,"missing_to":12}
```

**The robot must query the Hostex API directly to reconcile. Do not call the hotel website for recovery.** Relay IDs are not Hostex IDs. Use the robot’s separate credentials and last verified Hostex checkpoint to review relevant conversations and reservations, including overlap with retained notifications. Deduplicate by stable source IDs and persist outcomes before advancing that checkpoint. If coverage cannot be verified, alert an operator and leave the task pending.

In the single consumer, call `queue.reconcile_hostex(reconcile)` with an idempotent function `reconcile(missing_from, missing_to)` implementing that review. Only literal `True` completes a task. Other returns stop the pass; exceptions propagate and the current task remains pending. Alternatively, after verified reconciliation, run `python3 relay_client.py done hostex:6-12`. Never run competing consumers.

HTTP 401/403/404/410 (including a missing file after rotation) pauses the receiver without exiting or retrying. Monitor stderr for the alert. The empty `auth-paused` file in the private home prevents polling across restarts. To resume, stop the receiver, verify access and replace the URL in config.json with the current trusted URL. Only after resolving the cause, remove `auth-paused` and restart the receiver. If the file cannot be created, the pause lasts only for the current process; disable automatic restarts until fixed.

HTTPS redirects are never followed. Other failures including 429/503 back off from 30 seconds to 15 minutes, respecting longer numeric Retry-After values. Diagnostics omit credentials and response bodies. On persistent errors check permissions, disk space, and URL. Offline verification from the repository root: `python3 -B hotel-v3/tests/test_relay_client.py -v`.