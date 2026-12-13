<div align="center">

# php-s3

### The self-hosted S3-compatible object storage server that runs on shared hosting

[![License: Apache-2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-777BB4.svg)](https://php.net)
[![Tests](https://img.shields.io/badge/tests-239%20passing-brightgreen.svg)](https://php-s3.codaipro.com/docs/usage)
[![S3 API](https://img.shields.io/badge/S3-compatible-API-orange.svg)](https://php-s3.codaipro.com/docs/s3-compatibility)
[![Zero runtime deps](https://img.shields.io/badge/dependencies-zero-9cf.svg)](#features)

**Amazon S3 API — SigV4, multipart, presigned URLs, `aws-chunked` streaming — as a plain
PHP app you deploy like WordPress: upload, open the installer, point your AWS SDK at it.**

No Go binary. No Docker. No root. No daemon. No Composer dependencies at runtime.
Just PHP 8.1+ and MySQL/MariaDB on any Apache, LiteSpeed or cPanel shared host.
php-s3 is open-source software you install and operate on your own hosting account.
It does not require a php-s3 managed storage service or external queue/cache service.

[Why php-s3](#why-not-just-use-minio-or-anything-else) • [Features](#features) • [Quick start](#quick-start) • [S3 API coverage](#s3-api-coverage) • [Comparison](#how-php-s3-compares) • [Docs](#documentation)

</div>

---

## Why not just use MinIO (or anything else)?

Because MinIO needs a server you control — a Go binary, a long-running process, a port
to bind — and your $5/month cPanel plan can't give you any of that. And because the
other PHP S3 servers each fail a different way:

| You want… | The catch elsewhere | php-s3 |
|---|---|---|
| S3 on **shared hosting** (cPanel, LiteSpeed, no root) | MinIO/others need a server you administer | ✅ Plain `public/index.php` + `.htaccess`, install via browser |
| Signatures that are **actually verified** | lite-s3 parses SigV4 but the wired path never checks it (see [research](https://php-s3.codaipro.com/docs/research)) | ✅ Strict SigV4 — header + presigned + per-chunk chain, `hash_equals`, **no bypass flags** |
| Uploads of **big files in constant memory** | simple-php-s3-server buffers whole PUT bodies in RAM | ✅ Everything is a 64 KiB streaming loop, hash-while-writing |
| Listings that don't degrade | buckie/simple-php re-scan the directory per list page — O(n) | ✅ DB is the index; sharded object layout, pagination stays fast |
| Real S3 semantics (XML API, AWS error codes, composite ETags) | buckie-php isn't S3 at all; lite-s3's ETags aren't AWS-format | ✅ Spec-shaped: `md5(...)-N` multipart ETags, AWS error taxonomy |
| A project you can **read and audit** | heavyweight options hide behind frameworks | ✅ Framework-free layered core, research + architecture docs published with the project |

And unlike [opsfour/s3-server](https://github.com/opsfour/s3-server) — the best-in-class
PHP S3 server, which we openly credit as our quality bar — php-s3 doesn't require
PHP 8.4, Amp fibers and long-running workers. **Same correctness bar, deployable where
shared hosting exists.**

## How php-s3 compares

Fair summary of the four open-source PHP projects we studied in full source before
writing a line of code (audit: [project research](https://php-s3.codaipro.com/docs/research)):

| Capability | **php-s3** | [opsfour/s3-server](https://github.com/opsfour/s3-server) | [simple-php-s3-server](https://github.com/hochenggang/simple-php-s3-server) | [lite-s3](https://github.com/nityam2007/lite-s3) | [buckie-php](https://github.com/dynamiatools/buckie-php) |
|---|:-:|:-:|:-:|:-:|:-:|
| Real S3 XML API + SigV4 | ✅ | ✅ | ✅ | ⚠️ | ❌ |
| Signature verified on every request | ✅ | ✅ | ⚠️ | ❌ | n/a |
| Runs on shared hosting (PHP 8.1, no daemon) | ✅ | ❌ | ✅ | ✅ | ✅ |
| Streaming PUT/GET (constant memory) | ✅ | ✅ | ❌ | ⚠️ | ✅ |
| DB-indexed listings (no full scans) | ✅ | ✅ | ❌ | ✅ | ❌ |
| Multipart with AWS-format ETag | ✅ | ✅ | ✅ | ⚠️ | ❌ |
| Presigned URLs (GET/PUT, expiry) | ✅ | ✅ | ⚠️ | ⚠️ | ❌ |
| `aws-chunked` + per-chunk signatures | ✅ | ✅ | ❌ | ❌ | ❌ |
| Automated tests in the repo | ✅ 239 | ✅ 745 | ⚠️ | ❌ | ✅ 56 |
| Web installer + admin panel | ✅ | ❌ | ❌ | ✅ | ❌ |
| Runtime dependencies | **0** | Amp + Symfony | 2 packages | 0 | 0 |

✅ supported & proven · ⚠️ partial or broken · ❌ not supported

## Features

- **File browser deletion** — select object and folder checkboxes to reveal the Delete
  action. After confirmation, selected objects and all descendants of selected folder
  prefixes are permanently deleted; unselected objects outside those prefixes are kept.
- **S3-compatible API** — buckets, objects, `ListObjectsV1/V2` (prefix, delimiter,
  continuation tokens), `DeleteObjects` batch, Range/206 for video seeking, `CopyObject`
- **AWS Signature Version 4** — header mode and presigned URLs (1–604800 s expiry),
  ±900 s skew, `host` required in SignedHeaders, constant-time comparison, payload hash
  verified against the streamed body
- **`aws-chunked` streaming uploads** — signed chunk chains and unsigned-trailer framing,
  verified per chunk; tampered chunks rejected with `SignatureDoesNotMatch`
- **Multipart uploads** — create / uploadPart / complete / abort / listUploads / listParts,
  AWS-format composite ETags, 5 MiB minimum-part enforcement (`EntityTooSmall`)
- **Streaming everything** — bodies are pumped in 64 KiB chunks while MD5/SHA-256 are
  computed on the fly; nothing ever loads a whole object into memory
- **Safe storage layout** — `sha256(key)`-sharded paths + UUID names: object keys never
  touch the filesystem path (traversal becomes structurally impossible), one directory
  never holds millions of entries, data root lives outside the web root
- **Shared-hosting plumbing** — `public/` docroot, `.htaccess` with the Authorization
  header passthrough SigV4 needs (Apache/LiteSpeed), dotfiles blocked, web installer
- **Multi-user consoles** — private buckets, user/admin roles, quota-aware uploads,
  bucket-scoped API keys, audit logs, and account/session controls
- **File manager and sharing** — browser uploads, copy/download/delete, and temporary
  signed links that can be shared without making a bucket public
- **Minimal admin** — session login with throttling, access-key management, bucket
  overview, usage stats, audit log
- **CLI** — `migrate`, `gc` (expired uploads + orphan temp files), `key:create`, `doctor`
- **Honest errors** — AWS error taxonomy with correct HTTP statuses + `RequestId`, so
  boto3, rclone and the AWS SDK fail gracefully instead of mysteriously
- **Zero runtime dependencies** — PHP ≥ 8.1 + `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`.
  PHPUnit/AWS SDK are dev-only.

## S3 API coverage

A feature counts as supported only when a test proves it through a real client:

| Area | Operations |
|---|---|
| Service | `ListBuckets`, `GET /_health` |
| Buckets | `CreateBucket`, `DeleteBucket` (empty only), `HeadBucket` |
| Objects | `PutObject`, `GetObject` (+ Range/206), `HeadObject`, `DeleteObject`, `CopyObject`* |
| Listing | `ListObjectsV1`, `ListObjectsV2` (prefix, delimiter/CommonPrefixes, markers, tokens) |
| Batch | `DeleteObjects` (≤1000 keys, Quiet mode) |
| Multipart | `CreateMultipartUpload`, `UploadPart`, `CompleteMultipartUpload`, `AbortMultipartUpload`, `ListMultipartUploads`, `ListParts` |
| Auth | SigV4 header, presigned query URLs, `aws-chunked` streaming |
| Next | checksum headers, conditional requests, boto3 suite, rclone docs |

\* routed and implemented; end-to-end proof pending.

Full matrix with evidence: **[S3 compatibility guide](https://php-s3.codaipro.com/docs/s3-compatibility).**

## Requirements

- PHP **8.1+** with `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`
- MySQL 5.7+ / MariaDB 10.3+ (any DB PDO can reach; migrations are portable)
- Apache / LiteSpeed / nginx / Caddy, or PHP's built-in server for development
- No Composer needed on the server (install with `--no-dev`, or upload `vendor/` from a dev machine)

## Quick start

### Shared hosting (cPanel / LiteSpeed / any PHP host)

```bash
git clone https://github.com/Luckyyaduvanshiofficial/php-s3.git
cd php-s3
composer install --no-dev        # or copy vendor/ from your dev machine
```

1. Point your domain (or subdomain) document root at `public/`
2. Visit `https://your-domain.example/install` and enter the MySQL database name,
   username, password, then your admin username and password. The installer builds the
   MySQL connection settings and chooses a private data directory automatically.
3. Log in as administrator and create a user with a storage quota
4. Sign in as the user, create a private bucket, and create a bucket-scoped API key
5. Point any S3 client at your domain — **path-style**, custom endpoint

The user **File Manager** lets account owners upload, copy, download, and delete their
objects. The upload form's **Folder** field accepts a bucket-relative path such as
`path/to/folder/` (trailing slash optional); uploading `test.txt` produces the key
`path/to/folder/test.txt`. It defaults to the folder currently being browsed; clear it
to upload at the bucket root. Create a temporary one-hour share link for a file; it is
signed with an enabled,
read-authorized key scoped to that bucket. For S3 client setup, open **Connect** to copy
the endpoint and configuration examples. No file or database is sent to a php-s3 service.

### Local development

```bash
git clone https://github.com/Luckyyaduvanshiofficial/php-s3.git
cd php-s3
composer install
php -S 127.0.0.1:8099 -t public public/index.php
# open http://127.0.0.1:8099/install
```

### Docker webhook test environment

This local-only Compose stack includes php-s3, MariaDB, a worker that delivers queued
events every minute, and an HTTP receiver that displays incoming JSON on its console:

```bash
docker compose -f compose.webhooks.yml up --build -d --wait
docker compose -f compose.webhooks.yml logs -f receiver
```

Open **http://localhost:8099/_admin/login** and sign in as `admin` with password
`webhook-test-admin`. The `datasets` bucket is created automatically. On **Create or
manage webhooks**, select that bucket and your event types, enter URL
`http://receiver:8080/storage/events` and bearer token `webhook-test-token`.
Use the Docker service name, not `localhost`, for outgoing webhook URLs.
Upload/delete files in the file manager; open/download an object to generate GET.
The receiver prints the event body to stdout and acknowledges it with HTTP 202;
it does not print the Authorization header.

The receiver is also reachable from the host at **http://localhost:8098/storage/events**.
Override `PHPS3_TEST_PORT`, `PHPS3_HOOK_PORT`, `PHPS3_TEST_ADMIN_USERNAME`,
`PHPS3_TEST_ADMIN_PASSWORD`, or `PHPS3_WEBHOOK_TOKEN` in your shell before starting
Compose. Admin credentials are seeded only when the account is first created.
Both exposed ports bind to 127.0.0.1; these HTTP endpoints and development passwords
are not appropriate for production.

```bash
docker compose -f compose.webhooks.yml exec app php cli/php-s3.php key:create --owner=1 --buckets=datasets
docker compose -f compose.webhooks.yml logs -f worker   # delivery results
docker compose -f compose.webhooks.yml down            # keep data for next run
# Optional reset: the following permanently removes this stack's test data:
docker compose -f compose.webhooks.yml down -v
```

S3 clients use endpoint `http://localhost:8099`, region `us-east-1`, path-style URLs,
and the credentials returned by `key:create` (or created in the admin panel).
The named volumes retain the database, object data, and encryption key across restarts.
Rebuild with `up --build -d --wait` after changing PHP source; no source directories
or existing configuration files are mounted into the test app.

### Use it with the official AWS SDK for PHP

```php
use Aws\S3\S3Client;

$s3 = new S3Client([
    'version' => 'latest',
    'region'  => 'us-east-1',
    'endpoint' => 'https://your-domain.example',   // your php-s3 URL
    'use_path_style_endpoint' => true,             // required (path-style)
    'credentials' => [
        'key'    => 'AKIA...',
        'secret' => '...',
    ],
]);

$s3->createBucket(['Bucket' => 'media']);
$s3->putObject([
    'Bucket' => 'media',
    'Key'    => 'video.mp4',
    'SourceFile' => __DIR__ . '/video.mp4',
]);

// Multipart, ranged downloads and presigned URLs work unchanged:
$cmd = $s3->getCommand('GetObject', ['Bucket' => 'media', 'Key' => 'video.mp4']);
$url = (string) $s3->createPresignedRequest($cmd, '+1 hour')->getUri();
```

## Architecture

```
                       ┌────────────────────────────────────────────┐
   S3 client ──HTTP──► │ public/index.php  (only web-reachable file)│
  (SDK, rclone, …)     └──────────────┬─────────────────────────────┘
                                      ▼
        ┌──────────────┬──────────────┼──────────────┬───────────────┐
        ▼              ▼              ▼              ▼               ▼
   Http/Request   Auth/SigV4     S3/Operation    Admin panel     XML/Error
   (only layer      (header +     resolver ──►  (session auth,   (AWS taxonomy,
    touching        presigned +    dispatches    keys, usage)     XXE-safe)
    $_SERVER)       aws-chunked)   to handlers
                                      ▼
                          S3/Handlers ──► Storage/ (streaming put/get,
                                          sharded FS + MySQL index)
```

The following Mermaid flow is the request and storage path from the Tldraw architecture:

```mermaid
flowchart LR
    Client["S3 SDK / rclone / browser"] --> HTTPS["HTTPS request"]
    HTTPS --> PHP["PHP application"]
    PHP --> Auth{"SigV4 valid?"}
    Auth -- No --> Error["S3 error response"]
    Auth -- Yes --> Principal["Resolve active user and API key"]
    Principal --> Policy["Check bucket ownership, key scope, and permissions"]
    Policy --> Quota{"Quota available?"}
    Quota -- No --> Error
    Quota -- Yes --> Handler["S3 operation handler"]
    Browser["User / admin console"] --> Session["Session authentication + CSRF"]
    Session --> Policy
    Handler --> Files["Private filesystem<br/>streamed and atomic object writes"]
    Handler --> DB["Self-hosted MySQL/MariaDB<br/>users, buckets, object index, keys, audit"]
```

All runtime components are part of the application and the operator's hosting account:
PHP, MySQL/MariaDB, the private data directory, and the web server. The owner supplies
and administers those resources; php-s3 does not provide hosted storage.

- **One stack, one entrypoint** — no framework, no middleware maze, one request path
- **Transport-agnostic core** — nothing outside `Http/` reads `$_SERVER`; auth, XML,
  routing and errors are pure functions over strings/arrays
- **Staging + atomic rename** — objects become visible only when fully written
- Full design rationale: **[Architecture](https://php-s3.codaipro.com/docs/architecture)** ·
  source audit of the four reference projects: **[Research](https://php-s3.codaipro.com/docs/research)**

## Diagrams

**Platform navigation** — user console vs admin console map, in front of the SigV4 S3 API.

![Platform navigation](public/01%20%E2%80%94%20PLATFORM%20NAVIGATION.svg)

**User onboarding** — register, sign in, create bucket, scoped key, configure client, upload.

![User onboarding](public/02%20%E2%80%94%20USER%20ONBOARDING.svg)

**Bucket management** — object browser, settings, private by default, delete only when empty.

![Bucket management](public/03%20%E2%80%94%20BUCKET%20MANAGEMENT.svg)

**Admin operations** — dashboard, users, storage, security, system settings.

![Admin operations](public/04%20%E2%80%94%20ADMIN%20OPERATIONS.svg)

**S3 authorization pipeline** — verify SigV4, resolve principal, enforce permissions, audit.

![S3 authorization pipeline](public/05%20%E2%80%94%20S3%20AUTHORIZATION%20PIPELINE.svg)

**Shared hosting deployment** — PHP app, MySQL, private filesystem, HTTPS domain.

![Shared hosting deployment](public/06%20%E2%80%94%20SHARED%20HOSTING%20DEPLOYMENT.svg)

## Security

- Strict SigV4 with **no bypass flags and no "simple auth" mode** — every S3 request signed
- Account sessions and S3 credentials both require active accounts; bucket ownership,
  key bucket scopes, and read/write permissions are enforced on the server
- Permission checked **before** existence (403 ≠ 404, anti-enumeration)
- `hash_equals` for every signature, secret, and ETag comparison
- Bucket-name grammar + segment-based key canonicalization + `^[a-f0-9]{32}$` uploadId
  whitelist — traversal defense by validation, not by sanitizing after the fact
- XXE-safe XML (`DOCTYPE`/`ENTITY` rejected before parse, `LIBXML_NONET`, 8 MiB cap)
- Objects stored outside the web root; engine-off rules for data dirs; dotfiles denied
- Login throttling + audit log in the admin panel; secrets shown once, at creation

## CLI

```bash
php cli/php-s3.php migrate              # apply schema migrations (idempotent)
php cli/php-s3.php doctor               # environment / config health check
php cli/php-s3.php gc                   # purge expired multipart uploads + temp files
php cli/php-s3.php key:create --owner=1 --buckets='*' --description=ci
php cli/php-s3.php webhook:deliver      # deliver due webhook events
```

### Object webhooks

Open **Create or manage webhooks** at the bottom of **Admin shortcuts**. Each webhook
has its own URL, selected buckets and PUT/GET/DELETE events, bearer token, and optional
case-sensitive key prefix/suffix (both must match when supplied). Administrators can
subscribe to any bucket; each administrator manages their own webhooks. Deleting a
webhook also removes its queued events, but cannot recall an HTTP request already in flight.

Existing installations must run `php cli/php-s3.php migrate` before using this feature.
Configure a hosting cron job every minute, using absolute paths:

```cron
* * * * * /usr/bin/php /path/to/php-s3/cli/php-s3.php webhook:deliver
```

The worker POSTs JSON with `Authorization: Bearer <token>` (the token is sent verbatim;
if a receiver expects base64, supply the already-encoded token). Prefer HTTPS: HTTP
exposes the token in transit. Stored tokens reuse the access-key AES-256-GCM encryption
and the master `secret_key` outside the web root; tokens are not displayed or logged.
Outbound HTTP/HTTPS stream wrappers (`allow_url_fopen`) and network access are required.
Only trusted administrators can configure targets, including private-network URLs.
Redirects are not followed, and TLS certificates are verified.

Bodies follow MinIO's `EventName`, `Key`, `Records` envelope and S3 record structure.
`Records[].s3.object.key` is percent-encoded (including slashes and spaces), while
top-level `Key` is `bucket/decoded-key`. PUT subscriptions receive `s3:ObjectCreated:Put`,
`s3:ObjectCreated:Copy`, and `s3:ObjectCreated:CompleteMultipartUpload`; GET receives
`s3:ObjectAccessed:Get` (including range reads, excluding HEAD/304); DELETE receives
`s3:ObjectRemoved:Delete` for existing objects, including batch deletes. Browser
uploads/copies/deletes also enqueue events; download/share links emit GET when fetched.
Unlike MinIO, `eventSource` identifies `php-s3:s3`, principals identify the signing
access key (or browser user), and MinIO-only deployment/origin fields are omitted.

No outgoing delivery occurs on the object request path. Queued events are attempted
on the next cron run; non-2xx responses and transport failures retry after 2, 4, 8, ...
minutes, and undelivered events are abandoned after 24 hours from creation. The worker
handles up to 100 events per run (`--limit=1` through `--limit=1000`); tune cron capacity
for your traffic. Delivery is at least once, not ordered: receivers should deduplicate
using `Records[].s3.object.sequencer`, which remains unchanged across retries.
Failures/expiry are logged without tokens or response bodies.

The webhook integration tests exercise a real MySQL/MariaDB schema and local HTTP
receiver. To run them, set `PHPS3_WEBHOOK_TEST_DSN` to a test server DSN (for example
`mysql:host=127.0.0.1;port=3306`), plus `PHPS3_WEBHOOK_TEST_USER` and
`PHPS3_WEBHOOK_TEST_PASSWORD`, then run `composer test`. That account must be allowed
to create/drop databases: each test creates and removes its own randomly named database.

## Testing

```bash
composer test            # PHPUnit unit and integration suites
composer test:all         # PHPUnit + PHP syntax checks
```

To include a live S3 API smoke test, point it at a disposable test instance and use
an access key allowed to create and delete buckets and objects. The smoke test creates
a uniquely named temporary bucket and removes it when finished:

```bash
PHP_S3_E2E=1 \
PHP_S3_ENDPOINT=https://s3.example.test \
PHP_S3_ACCESS_KEY_ID=your-test-key \
PHP_S3_SECRET_ACCESS_KEY=your-test-secret \
composer test:all
```

The live smoke test checks bucket creation, put/get/head, ListObjectsV2, CopyObject,
multipart upload, batch deletion, and cleanup. Do not point it at a production bucket
or use production credentials.

The compatibility claims are backed by a live end-to-end harness that drives a running
server with the **real `aws/aws-sdk-php`** plus raw-wire SigV4/aws-chunked probes
(presign expiry, multipart ETags, tampered-chunk rejection). Operation-by-operation
evidence lives in the [S3 compatibility guide](https://php-s3.codaipro.com/docs/s3-compatibility).

## Project status & roadmap

| Phase | Scope | Status |
|---|---|---|
| 1 · Research | Full source audit of 4 reference projects | ✅ [Research](https://php-s3.codaipro.com/docs/research) |
| 2 · Architecture | Design decisions recorded before code | ✅ [Architecture](https://php-s3.codaipro.com/docs/architecture) |
| 3 · MVP | SigV4, buckets, objects, ranges, listing, installer, CLI | ✅ shipped |
| 4 · S3 compatibility | Presigned, DeleteObjects, multipart, aws-chunked | ✅ shipped · [matrix](https://php-s3.codaipro.com/docs/s3-compatibility) |
| 5 · Hardening | S3 rate limits, quotas, CORS, public-read policy, recovery | 🚧 in progress |
| 6 · Documentation | Deployment guides, boto3/rclone suites, SDK matrix CI | 🚧 next |

**Contributions welcome** — especially: boto3 compatibility suite, rclone/AWS CLI smoke
docs, `x-amz-checksum-*`, conditional requests, CI workflow.

## Documentation

- [S3 compatibility](https://php-s3.codaipro.com/docs/s3-compatibility) — operation-by-operation support matrix with evidence
- [Architecture](https://php-s3.codaipro.com/docs/architecture) — system design, storage layout, and auth flow
- [Research](https://php-s3.codaipro.com/docs/research) — source audits and attribution
- [CHANGELOG-style commit history](https://github.com/Luckyyaduvanshiofficial/php-s3/commits/main) — small, genuine, reviewable commits

## Contributing

1. Fork & create a feature branch (`feat/…`, `fix/…`, `docs/…`)
2. Keep the rules: zero runtime dependencies · no `$_SERVER` outside `Http/` ·
   no bypass flags in auth · features ship with a test that proves them end-to-end
3. `composer test` must stay green; keep commits small and honest
4. Open a PR

## License

[Apache-2.0](LICENSE) © 2026 codaipro — Lucky Yaduvanshi.

Built on ideas (never copied code) from a line of open-source projects — our thanks:

- [delight-im/PHP-Auth](https://github.com/delight-im/PHP-Auth) (MIT) — password/session primitives adapted for the admin panel
- [opsfour/s3-server](https://github.com/opsfour/s3-server), [simple-php-s3-server](https://github.com/hochenggang/simple-php-s3-server),
  [lite-s3](https://github.com/nityam2007/lite-s3), [buckie-php](https://github.com/dynamiatools/buckie-php) —
  studied in full; attribution and research notes are in the [project documentation](https://php-s3.codaipro.com/docs/research)

S3-compatible is a description of API behavior. php-s3 is not affiliated with,
endorsed by, or connected to Amazon Web Services.
