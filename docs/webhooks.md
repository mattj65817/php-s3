php-s3 can notify HTTP endpoints when objects are written (PUT), read (GET), or
deleted (DELETE). Requests and bodies are modeled on MinIO bucket notifications, so a
receiver written for MinIO webhook events needs few or no changes.

This document is written to be handed to a person or an agent. It covers:

1. [Scheduling the delivery worker (cron)](#1-schedule-the-delivery-worker-cron)
2. [Implementing a receiver](#2-implement-a-receiver)
3. [Creating webhooks in the admin UI](#3-create-webhooks-in-the-admin-ui)

## How delivery works

```mermaid
sequenceDiagram
    participant C as S3 client / browser
    participant S as php-s3
    participant Q as webhook_queue (MySQL)
    participant W as webhook:deliver (cron)
    participant R as Your receiver
    C->>S: PUT / GET / DELETE object
    S->>Q: insert one row per matching webhook
    S-->>C: normal S3 response (no network call to R)
    W->>Q: claim due rows
    W->>R: POST JSON, Authorization: Bearer <token>
    R-->>W: 2xx = delivered, anything else = retry later
```

- Events are queued in the database during the object request. Nothing is sent
  until the CLI worker runs, so **webhooks do nothing until cron is configured**.
- Any `2xx` response acknowledges delivery and removes the event from the queue.
- Any other status, a timeout (10 seconds), a connection/TLS failure, or a redirect
  (`3xx`; redirects are never followed) counts as a failure.
- Retry schedule after a failure: the event becomes eligible again **5 minutes**
  later, then every **15 minutes**. It is sent on the first worker run after it
  becomes eligible, so the actual interval is rounded up to your cron interval.
- No attempt starts once **24 hours** have passed since the event's first attempt;
  the event is then discarded and the worker logs the discard. The window starts at
  the first attempt, not when the event was queued, so events queued while cron was
  not running still get a full 24 hours.
- Delivery is **at least once** and **not ordered**. See
  [Idempotency and ordering](#idempotency-and-ordering).

## 1. Schedule the delivery worker (cron)

The installer does not schedule the worker; this is an optional post-install step
needed only if you use webhooks. New installations already have the webhook tables.
Installations created before webhooks existed must first run:

```bash
php /path/to/php-s3/cli/php-s3.php migrate
```

### The command

```text
<php-cli> <php-s3-root>/cli/php-s3.php webhook:deliver [--limit=N]
```

- `<php-cli>`: absolute path to the host's **PHP CLI** binary, version 8.1 or later,
  with `pdo_mysql` and `openssl` loaded and `allow_url_fopen` enabled. Common paths:
  `/usr/bin/php`, `/usr/local/bin/php`, or a versioned binary such as
  `/opt/alt/php83/usr/bin/php` (cPanel/CloudLinux). Confirm with
  `<php-cli> -v`, which must report `(cli)`, not `(cgi-fcgi)`.
- `<php-s3-root>`: the directory that contains `src/` and `cli/`. In the standard
  layout this is the parent of `public/`; in a flat layout (where `index.php` sits
  next to `src/` in the document root) it is the document root itself.
- `--limit=N`: the maximum number of events delivered per run (1 to 1000, default 100).
- The worker finds `config.php` the same way the web app does (one level above
  `<php-s3-root>`, or inside it). If your config is elsewhere, prefix the command with
  `PHPS3_CONFIG=/absolute/path/to/config.php`.

### Interval

**Every minute is recommended.** Choose another interval if your host limits cron
frequency or you can accept longer delays; events simply wait in the queue until the
next run. Overlapping runs are safe: each event is leased to one worker at a time.

```cron
* * * * * /usr/bin/php /home/example/php-s3/cli/php-s3.php webhook:deliver >/dev/null
```

`>/dev/null` discards the per-run summary line (`webhooks: N delivered, N failed,
N abandoned`) so cron does not email it on every run. Errors are written to stderr and
still reach cron's mail or log.

### Register the entry

Hosting control panel (cPanel **Cron Jobs**, Hostinger **Cron Jobs**, Plesk
**Scheduled Tasks**, and similar):

1. Choose a custom schedule. Enter `*` in all five fields (minute, hour, day,
   month, weekday) for every minute, or for example `*/5` in Minute and `*` in
   the rest for every five minutes.
2. Command: `/usr/bin/php /home/example/php-s3/cli/php-s3.php webhook:deliver >/dev/null`
   (substitute your paths).
3. Save, then check the log or queue after the next run (see [Verify](#verify)).

Shell access (as the same account that owns the php-s3 files):

```bash
# Inspect first. "no crontab for <user>" means the table is empty.
crontab -l

# Add the entry, replacing any earlier php-s3 webhook:deliver line.
ENTRY='* * * * * /usr/bin/php /home/example/php-s3/cli/php-s3.php webhook:deliver >/dev/null'
{ crontab -l 2>/dev/null | grep -vF 'php-s3.php webhook:deliver'; echo "$ENTRY"; } | crontab -

crontab -l   # confirm the other entries are intact and the new line is present
```

Only run the pipeline if `crontab -l` succeeded or reported that no crontab exists;
if it fails for any other reason (for example a permission error), the pipeline would
replace the table with only the new line. Paths containing `%` must be written as
`\%` in a crontab line.

### Verify

```bash
/usr/bin/php /home/example/php-s3/cli/php-s3.php webhook:deliver
# webhooks: 0 delivered, 0 failed, 0 abandoned
```

A non-zero exit and an `error: ...` line indicate a configuration problem (for example
`not installed: open /install first`, or a database error). After cron is running,
the **Queued** column on the admin Webhooks page should return to 0 once your
receiver accepts events. If `log_file` is set in `config.php`, failed attempts
(with HTTP status and attempt number) and discards are written there as JSON lines,
without tokens, URLs, or response bodies.

## 2. Implement a receiver

### HTTP request

Each event is one request:

```http
POST /storage/events HTTP/1.1
Host: app.example.com
Content-Type: application/json
Authorization: Bearer <token>
User-Agent: php-s3/<version>
Content-Length: 1234
Connection: close

{"EventName":"s3:ObjectCreated:Put","Key":"datasets/incoming/photo.gif","Records":[...]}
```

| Item | Value |
|---|---|
| Method | Always `POST` |
| URL | Exactly the URL configured on the webhook (path and query string preserved) |
| `Authorization` | `Bearer <token>`, where `<token>` is the configured token, sent verbatim (not re-encoded). This is the only authentication mechanism. |
| `Content-Type` | `application/json` |
| Body | One JSON object (compact, UTF-8, forward slashes not escaped), one event per request |
| Timeout | The receiver must respond within **10 seconds** |
| Response | Only the status code is used. Return `2xx` to acknowledge; the response body is ignored. |
| Redirects | Not followed; a `3xx` is a failure |
| TLS | Certificates are verified for `https://` URLs |

Tokens are 1 to 4096 characters from `A-Z a-z 0-9 - . _ ~ + /` with optional trailing
`=` (the RFC 6750 `b64token` syntax). If a receiver expects a base64 value, configure
the already-encoded string.

### Event types

| Webhook event type | `EventName` | Emitted when |
|---|---|---|
| PUT | `s3:ObjectCreated:Put` | `PutObject`; browser uploads in the admin and user file managers |
| PUT | `s3:ObjectCreated:Copy` | `CopyObject`; copies made in the file managers |
| PUT | `s3:ObjectCreated:CompleteMultipartUpload` | A multipart upload completes |
| GET | `s3:ObjectAccessed:Get` | A `GetObject` returns `200` or `206` (range reads included), including presigned URLs, downloads, share links, and unsigned downloads from public folders (`principalId` is `anonymous`). Not emitted for `HEAD` or `304`. |
| DELETE | `s3:ObjectRemoved:Delete` | `DeleteObject`, each key in `DeleteObjects`, and deletions in the file managers. Only emitted if the object existed. |

### Body shape

```jsonc
{
  "EventName": "s3:ObjectCreated:Put",        // same as Records[0].eventName
  "Key": "datasets/incoming/photo 1.gif",     // "<bucket>/<decoded key>"
  "Records": [                                // always exactly one record
    {
      "eventVersion": "2.0",
      "eventSource": "php-s3:s3",             // MinIO sends "minio:s3"
      "awsRegion": "us-east-1",               // configured region
      "eventTime": "2026-12-13T14:23:12.268Z", // UTC, millisecond precision
      "eventName": "s3:ObjectCreated:Put",
      "userIdentity": { "principalId": "AKIA5G6ZLM3GOKHQ1XP7" },
      "requestParameters": {
        "principalId": "AKIA5G6ZLM3GOKHQ1XP7",
        "region": "us-east-1",
        "sourceIPAddress": "203.0.113.10"
      },
      "responseElements": {
        "x-amz-id-2": "74a8...41ce",          // SHA-256 of the request ID
        "x-amz-request-id": "6a712ac29f4c1e4d"
        // GET only: "content-length": "<bytes sent, as a string>"
      },
      "s3": {
        "s3SchemaVersion": "1.0",
        "configurationId": "Config",
        "bucket": {
          "name": "datasets",
          "ownerIdentity": { "principalId": "1" }, // php-s3 user ID of the bucket owner
          "arn": "arn:aws:s3:::datasets"
        },
        "object": {
          "key": "incoming%2Fphoto%201.gif",  // percent-encoded key (see below)
          "sequencer": "00066284A9010C83B2E4F422116032F2",
          // Omitted for s3:ObjectRemoved:Delete:
          "size": 16386,                      // bytes, integer
          "eTag": "a3e8ba693a96f83dce589269171d15ef", // no quotes
          "contentType": "image/gif",
          "userMetadata": {
            "content-type": "image/gif",
            "x-amz-meta-camera": "x100"       // one entry per x-amz-meta-* header
          }
        }
      },
      "source": {
        "host": "203.0.113.10",               // client IP
        "port": "",                           // always empty
        "userAgent": "aws-cli/2.32.23 ..."
      }
    }
  ]
}
```

Field notes:

- **Object key.** Top-level `Key` is `<bucket>/<key>` with the key unencoded. Bucket
  names never contain `/`, so split at the first `/`. `Records[0].s3.object.key` is
  the key alone, percent-encoded per RFC 3986 (`/` becomes `%2F`, space becomes
  `%20`, `+` becomes `%2B`); decode it with `decodeURIComponent` (JavaScript),
  `urllib.parse.unquote` (Python), or `rawurldecode` (PHP). Do not treat `+` as a
  space.
- **Principal.** For S3 API requests, `principalId` is the access key ID that signed
  the request (including presigned URLs). For actions in the admin or user file
  managers, it is the php-s3 username.
- **eTag.** For single-part objects this is the MD5 of the content. For multipart
  uploads it is the S3-style `<md5-of-part-md5s>-<part count>` value.
- **Deletes** contain only `key` and `sequencer` in `s3.object`.
- Unlike MinIO, php-s3 omits MinIO-specific deployment and origin fields, and
  `eventSource` is `php-s3:s3`. Do not rely on any field not shown above.

### Idempotency and ordering

- A retry sends the **exact same body**, including `sequencer` and `eventTime`.
  Use `Records[0].s3.object.sequencer` as the deduplication key.
- If several webhooks match the same object event, each receives its own request
  with the same body and the same `sequencer`. Deduplicate per endpoint (or include
  the endpoint in the key) if more than one webhook points at the same application.
- Events may arrive out of order, especially after retries. The first 16 hex
  characters of `sequencer` are the event time in microseconds; compare them (or
  `eventTime`) if you need to discard stale events, but do not assume strict
  ordering.
- Respond `2xx` as soon as the event is durably recorded, and do slow work
  asynchronously so you stay within the 10-second timeout. Return `2xx` for events
  you deliberately ignore, or they will be retried for 24 hours.

### Receiver checklist

1. Accept `POST` at the configured path and reject other methods.
2. Compare the entire `Authorization` header with `Bearer <token>` using a
   constant-time comparison; respond `401` on mismatch.
3. Require `Content-Type: application/json`, cap the body size (1 MiB is ample), and
   parse the JSON. Respond `400` for an invalid body; php-s3 will retry it, but it
   will never become valid, so log it.
4. Read `EventName`, then the bucket and key from `Key` (or from
   `Records[0].s3.bucket.name` and the decoded `Records[0].s3.object.key`).
5. Deduplicate on `sequencer`, record or enqueue the work, and respond `2xx` (for
   example `202 Accepted`).

### Examples

TypeScript (Node 18+, no framework):

```ts
import { createServer } from "node:http";
import { timingSafeEqual } from "node:crypto";

const expected = Buffer.from(`Bearer ${process.env.WEBHOOK_TOKEN}`);
const seen = new Set<string>(); // use durable storage in production

type S3Event = {
  EventName: "s3:ObjectCreated:Put" | "s3:ObjectCreated:Copy"
    | "s3:ObjectCreated:CompleteMultipartUpload"
    | "s3:ObjectAccessed:Get" | "s3:ObjectRemoved:Delete";
  Key: string;
  Records: [{
    eventTime: string;
    s3: {
      bucket: { name: string };
      object: { key: string; sequencer: string; size?: number; eTag?: string; contentType?: string };
    };
  }];
};

createServer((req, res) => {
  const auth = Buffer.from(req.headers.authorization ?? "");
  if (req.method !== "POST" || req.url !== "/storage/events") {
    res.writeHead(404).end();
    return;
  }
  if (auth.length !== expected.length || !timingSafeEqual(auth, expected)) {
    res.writeHead(401).end();
    return;
  }
  const chunks: Buffer[] = [];
  let size = 0;
  req.on("data", (c: Buffer) => {
    size += c.length;
    if (size > 1 << 20) req.destroy();
    else chunks.push(c);
  });
  req.on("end", () => {
    let event: S3Event;
    try {
      event = JSON.parse(Buffer.concat(chunks).toString("utf8"));
    } catch {
      res.writeHead(400).end();
      return;
    }
    const record = event.Records[0];
    const bucket = record.s3.bucket.name;
    const key = decodeURIComponent(record.s3.object.key);
    if (!seen.has(record.s3.object.sequencer)) {
      seen.add(record.s3.object.sequencer);
      console.log(event.EventName, bucket, key); // hand off to a queue here
    }
    res.writeHead(202).end();
  });
}).listen(8080);
```

PHP:

```php
<?php
$expected = 'Bearer ' . getenv('WEBHOOK_TOKEN');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
if (!hash_equals($expected, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    http_response_code(401);
    exit;
}
$event = json_decode((string) file_get_contents('php://input', false, null, 0, 1048576), true);
if (!is_array($event) || !isset($event['Records'][0]['s3'])) {
    http_response_code(400);
    exit;
}
$record = $event['Records'][0];
$bucket = $record['s3']['bucket']['name'];
$key = rawurldecode($record['s3']['object']['key']);
$sequencer = $record['s3']['object']['sequencer'];
// Deduplicate on $sequencer, then record or enqueue the work.
http_response_code(202);
```

On Apache, PHP may not see the `Authorization` header unless the server passes it
through (for example `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` or the
`CGIPassAuth On` directive).

### Testing a receiver

Send a sample event with curl:

```bash
curl -i https://app.example.com/storage/events \
  -H 'Authorization: Bearer your-token' \
  -H 'Content-Type: application/json' \
  --data '{"EventName":"s3:ObjectRemoved:Delete","Key":"datasets/incoming/photo 1.gif","Records":[{"eventVersion":"2.0","eventSource":"php-s3:s3","awsRegion":"us-east-1","eventTime":"2026-12-13T14:24:24.574Z","eventName":"s3:ObjectRemoved:Delete","userIdentity":{"principalId":"AKIA5G6ZLM3GOKHQ1XP7"},"requestParameters":{"principalId":"AKIA5G6ZLM3GOKHQ1XP7","region":"us-east-1","sourceIPAddress":"203.0.113.10"},"responseElements":{"x-amz-id-2":"59938d4cf9bcb70ce703018c8e6156d08376c6c4249972ac285a0b16278cf0b7","x-amz-request-id":"c9b2685053d2e552"},"s3":{"s3SchemaVersion":"1.0","configurationId":"Config","bucket":{"name":"datasets","ownerIdentity":{"principalId":"1"},"arn":"arn:aws:s3:::datasets"},"object":{"key":"incoming%2Fphoto%201.gif","sequencer":"00066284AE969A7B836EF156D0036C44"}},"source":{"host":"203.0.113.10","port":"","userAgent":"curl/8.5.0"}}]}'
```

For end-to-end testing, the repository includes a Docker Compose stack with php-s3, a
worker that runs every minute, and a receiver that prints each event. See
"Docker webhook test environment" in the [README](../README.md#docker-webhook-test-environment).

## 3. Create webhooks in the admin UI

Webhooks are managed by **administrators** only. Each administrator sees and manages
only the webhooks they created, but can subscribe to any bucket. There is no JSON
API for webhook management.

### Steps

1. Sign in at `https://<your-php-s3-host>/_admin/login` with an administrator account.
2. On the dashboard, find the **Admin shortcuts** panel and click
   **Create or manage webhooks** (the last item). This opens `/_admin/webhooks`.
3. In **Create webhook**, fill in:
   - **Webhook URL**: the receiver URL, `http://` or `https://`, at most 2048
     characters, no `user:password@` and no `#fragment`. Use HTTPS outside a trusted
     network; over HTTP the token is visible in transit.
   - **Buckets**: select one or more buckets (Ctrl/Cmd-click to select several).
   - **Event types**: check one or more of PUT, GET, DELETE.
   - **Bearer token**: the secret your receiver expects (see token rules above). It
     is stored encrypted and is never displayed again; to change it, delete the
     webhook and create a new one.
   - **Key prefix** / **Key suffix** (optional): case-sensitive literal matches on the
     decoded object key, for example prefix `incoming/` and suffix `.gif`. No
     wildcards. When both are set, both must match. Each is at most 1024 bytes.
4. Click **Create webhook**. A "Webhook created." message appears and the webhook is
   listed under **Configured webhooks**, with its **Queued** count.
5. Make sure the delivery worker is scheduled ([section 1](#1-schedule-the-delivery-worker-cron)).
6. To remove a webhook, click its **Delete** button and confirm. This also discards
   its queued events; a request already in progress cannot be recalled. To change a
   webhook, delete it and create a new one.

The webhook takes effect for object requests made after it is created; earlier
activity is not replayed.

### Scripting the form

For automation, the page can be driven with ordinary form posts and a session cookie.
Every POST requires the session's CSRF token from the most recently loaded page.
Failed sign-ins are limited to 10 per hour per IP address.

```bash
set -euo pipefail
BASE=https://storage.example.com
JAR=$(mktemp)
csrf() { sed -n 's/.*name="_csrf" value="\([^"]*\)".*/\1/p' | head -n1; }

# Sign in (expect 302 to /_admin).
TOKEN=$(curl -fsS -c "$JAR" -b "$JAR" "$BASE/_admin/login" | csrf)
curl -fsS -c "$JAR" -b "$JAR" -o /dev/null \
  --data-urlencode "_csrf=$TOKEN" \
  --data-urlencode "username=$ADMIN_USER" \
  --data-urlencode "password=$ADMIN_PASSWORD" \
  "$BASE/_admin/login"

# Load the page; bucket IDs are the <option value> attributes of the Buckets list.
PAGE=$(curl -fsS -c "$JAR" -b "$JAR" "$BASE/_admin/webhooks")
TOKEN=$(printf '%s' "$PAGE" | csrf)
BUCKET_ID=$(printf '%s' "$PAGE" | sed -n 's|.*<option value="\([0-9]*\)">datasets</option>.*|\1|p' | head -n1)

# Create (expect 303 back to /_admin/webhooks). Repeat buckets[] and events[] as needed.
curl -fsS -c "$JAR" -b "$JAR" -o /dev/null \
  --data-urlencode "_csrf=$TOKEN" -d action=create \
  --data-urlencode "url=https://app.example.com/storage/events" \
  --data-urlencode "buckets[]=$BUCKET_ID" \
  -d 'events[]=PUT' -d 'events[]=DELETE' \
  --data-urlencode "token=$WEBHOOK_TOKEN" \
  --data-urlencode "key_prefix=incoming/" \
  --data-urlencode "key_suffix=" \
  "$BASE/_admin/webhooks"

# The outcome is the status message on the next page load.
curl -fsS -c "$JAR" -b "$JAR" "$BASE/_admin/webhooks" | grep -o 'class="flash"[^<]*<'
rm -f "$JAR"
```

The result appears as the status message: `Webhook created.` on success, or a
validation error such as `Select one or more event types: PUT, GET, DELETE.` To
delete, post `_csrf`, `action=delete`, and `id=<webhook id>`; the ID is the hidden
`id` input in that webhook's row.
