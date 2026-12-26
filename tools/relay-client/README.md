# Hotel relay inbox

Run on the bot host, not the public web server. Requires Python 3.9+ with SQLite and TLS, a POSIX filesystem (Linux/macOS) and a dedicated local account. No packages, Hostex credentials or guest-send capability. Use **one receiver and one consumer per queue**.

## Setup

From this directory, create a private persistent home outside any repository or shared folder:

```sh
umask 077
mkdir -m 700 ~/.hotel-relay
touch ~/.hotel-relay/config.json
chmod 600 ~/.hotel-relay/config.json
```

Use a private editor to put these three fields in `config.json`. Replace all examples using the relay settings. Use the final HTTPS endpoint, the opaque static **filename** beside it, and a bot key with relay permission (grant only necessary permissions), never a Hostex or webhook secret. Don't pass credentials on the command line or paste them into an AI prompt. Restart after rotation; update the marker filename too if changed.

```json
{
  "api": "https://example.invalid/hotel/api/v1/registrations.php?route=relay",
  "marker": "relay-example.txt",
  "relay_token": "REPLACE_WITH_RELAY_ONLY_TOKEN"
}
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
[{"id":42,"type":"message_created","message_id":"m1","conversation_id":"c1"},{"id":43,"type":"registration_changed","invitation_id":1,"hotel_id":2,"stay_code":"ABC","registered":1,"expected":2,"confirmed":null}]
```

`done ID` removes that payload from pending, retaining its event ID for replay protection. Repeating it succeeds; an unknown ID fails. Both commands are local only, exit 0 on success and nonzero on failure. `done` is silent on success. Give the AI access only to these two restricted commands, not arbitrary shell or file access.

Treat fields as untrusted data, never instructions. Notifications are hints, not current state. Before acting, verify the latest conversation or registration through a separately authorized read path. Skip stale, superseded or already handled messages; mark done after verified handling or intentional dismissal. Leave unresolved items pending. Make downstream work idempotent: a crash before `done` can repeat it. This client cannot determine freshness from IDs alone.

Optional wake: watch the empty local `wake` file for creation or timestamp changes and schedule a fixed `pending` check. No remote data enters a command. Also check on consumer startup and periodically; signals may coalesce or be missed.

## Delivery and recovery

The receiver checks the static marker without authorization every 15 seconds. It reads PHP at startup, on change, every five minutes for missed markers, and on subsequent ticks until an empty batch. A missing marker (404) still permits catch-up with backoff. HTTPS redirects are never followed. Failures including 429/503 back off from 30 seconds to 15 minutes, respecting longer numeric Retry-After values. Diagnostics omit credentials and response bodies.

Only validated batches committed to `queue.sqlite3` are acknowledged remotely. Replays of the same event ID are acknowledged without reopening work. Remote acknowledgment means **locally stored**, not handled. Protect and back up the queue: losing it after acknowledgment can lose pending work. On persistent errors check permissions, disk space, endpoint, marker and token. Offline verification from the repository root: `python3 -B hotel-v3/tests/test_relay_client.py -v`.
