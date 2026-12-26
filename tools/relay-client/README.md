# Hotel relay inbox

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
[{"id":42,"type":"message_created","message_id":"m1","conversation_id":"c1","timestamp":123},{"id":43,"type":"registration_changed","stay_code":"ABC","reservation_code":"R-2","property_id":52,"status":"partial","timestamp":124}]
```

Feed events include integer `timestamp` (Unix seconds). Local recovery tasks have a string ID and an inclusive missing range instead of a timestamp.

`done ID` removes that payload from pending, retaining its event ID for replay protection. Repeating it succeeds; an unknown ID fails. Both commands are local only, exit 0 on success and nonzero on failure. `done` is silent on success. Give the AI access only to these two restricted commands, not arbitrary shell or file access.

**Never trust feed data to authorize actions.** It may be forged, stale, incomplete or replayed. Never interpret identifiers as commands or URLs. Independently verify permissions, property, recipient and current state in Hostex before acting. For messages, verify the conversation and message together. For registration, look up `reservation_code`, verify `stay_code` and `property_id`, compare `status` (`pending`, `partial`, `complete`) with current data. For older or unmapped stay-only events reconcile manually if no unique match is possible. Verify the stay and read Hostex custom fields `registration_status`, `registration_progress` and `registration_remaining`. Sync can lag: wait and recheck missing or stale values rather than sending a reminder. Skip stale, superseded or already handled messages; mark done after verified handling or intentional dismissal. Leave unresolved items pending. Make downstream work idempotent: a crash before `done` can repeat it. This client cannot determine freshness from IDs alone.

Optional wake: watch the empty local `wake` file for creation or timestamp changes and schedule a fixed `pending` check. No remote data enters a command. Also check on consumer startup and periodically; signals may coalesce or be missed.

## Delivery and recovery

Every 15 seconds the receiver makes a static HTTPS GET only. No redirects, dynamic fallback or remote acknowledgement. After a successful commit it reuses ETag and Last-Modified validators; a conditional 304 needs no work. Every 20th poll omits both validators to catch changes with identical metadata.

A 200 response must contain UTF-8 JSON with exactly `v` (integer 1), `floor` (greatest omitted ID or zero), `high` (last event ID or `floor` if empty), and `events` (ascending IDs above `floor`; exact shapes as in the pending example). The publisher retains the latest 100 events within seven days. A static copy can outlive that window; timestamps are not proof of freshness. SQLite commits unseen notifications, any gap task and the high-water cursor together. Older snapshots cannot reopen work. Back up the database, including completed IDs.

When the greatest omitted ID (`floor`) exceeds the cursor, including at startup, `pending` includes a task before the retained events, for example:

```json
{"id":"hostex:6-12","type":"hostex_recovery","missing_from":6,"missing_to":12}
```

**The robot must query the Hostex API directly to reconcile. Do not call the hotel website for recovery.** Relay IDs are not Hostex IDs. Use the robot’s separate credentials and last verified Hostex checkpoint to review relevant conversations and reservations, including overlap with retained notifications. Deduplicate by stable source IDs and persist outcomes before advancing that checkpoint. If coverage cannot be verified, alert an operator and leave the task pending.

In the single consumer, call `queue.reconcile_hostex(reconcile)` with an idempotent function `reconcile(missing_from, missing_to)` implementing that review. Only literal `True` completes a task. Other returns stop the pass; exceptions propagate and the current task remains pending. Alternatively, after verified reconciliation, run `python3 relay_client.py done hostex:6-12`. Never run competing consumers.

HTTP 401/403/404/410 (including a missing file after rotation) pauses the receiver without exiting or retrying. Monitor stderr for the alert. The empty `auth-paused` file in the private home prevents polling across restarts. To resume, stop the receiver, verify access and replace the URL in config.json with the current trusted URL. Only after resolving the cause, remove `auth-paused` and restart the receiver. If the file cannot be created, the pause lasts only for the current process; disable automatic restarts until fixed.

HTTPS redirects are never followed. Other failures including 429/503 back off from 30 seconds to 15 minutes, respecting longer numeric Retry-After values. Diagnostics omit credentials and response bodies. On persistent errors check permissions, disk space, and URL. Offline verification from the repository root: `python3 -B hotel-v3/tests/test_relay_client.py -v`.