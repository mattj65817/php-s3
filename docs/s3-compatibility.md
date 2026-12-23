A feature is "supported" only when a test proves it through a real client
(opsfour's support-matrix pattern). Evidence is one of:

- **unit** — `tests/Unit/*` (parsers, crypto, repositories, filters)
- **smoke** — `tmp/smoke.sh` end-to-end run against a live server
  (`aws/aws-sdk-php` over HTTP, plus raw-wire checks where noted)
- **pending** — implemented or routed, but not yet proven end-to-end

Run everything:

```sh
podman exec -w "$PWD" lerd-php85-fpm sh -c 'php vendor/bin/phpunit'
podman exec -w "$PWD" lerd-php85-fpm sh tmp/smoke.sh   # expect: SMOKE OK
```

## Phase 4 status (Core S3 compatibility)

| Area | Operation | Status | Evidence |
|---|---|---|---|
| Auth | SigV4 header mode | <span class="mark mark--yes">yes</span> | smoke (all requests), `CanonicalRequestTest`, `AuthenticatorTest` |
| Auth | SigV4 presigned (query) | <span class="mark mark--yes">yes</span> | smoke (GET/PUT, expiry), `AuthenticatorTest` (incl. unsorted-query wire fix) |
| Auth | aws-chunked streaming (signed chain) | <span class="mark mark--yes">yes</span> | smoke 8b raw-wire PUT round-trip + tamper → 403, `ChunkedDecoderTest` |
| Auth | aws-chunked unsigned-trailer framing | <span class="mark mark--yes">yes</span> | `ChunkedDecoderTest` |
| Auth | Streaming sentinel / decoded-length validation | <span class="mark mark--yes">yes</span> | `AuthenticatorTest`, `ObjectHandler` guard |
| Service | `ListBuckets`, `GET /_health` | <span class="mark mark--yes">yes</span> | smoke 1 |
| Buckets | `CreateBucket`, `DeleteBucket` (empty only), `HeadBucket` | <span class="mark mark--yes">yes</span> | smoke 8 (`createBucket`/`deleteBucket`) |
| Objects | `PutObject` (metadata, Content-Type, streaming body) | <span class="mark mark--yes">yes</span> | smoke 8, smoke 8b |
| Objects | `GetObject` (+ Range/206), `HeadObject`, `DeleteObject` | <span class="mark mark--yes">yes</span> | smoke 8 |
| Objects | `CopyObject` | <span class="mark mark--partial">pending</span> | routed (`OperationResolverTest`), no e2e proof yet |
| Listing | `ListObjectsV1` + `ListObjectsV2` (prefix/delimiter/token) | <span class="mark mark--yes">yes</span> | smoke 8 (`listObjectsV2`) |
| Batch | `DeleteObjects` (≤1000, Quiet, idempotent) | <span class="mark mark--yes">yes</span> | smoke 8, `XmlParserTest` |
| Multipart | `CreateMultipartUpload`, `UploadPart` | <span class="mark mark--yes">yes</span> | smoke 8 (`MultipartUploader`) |
| Multipart | `CompleteMultipartUpload` (composite ETag `…-N`) | <span class="mark mark--yes">yes</span> | smoke 8, `MultipartStorageTest` |
| Multipart | `ListParts`, `ListMultipartUploads`, `AbortMultipartUpload` | <span class="mark mark--yes">yes</span> | smoke 8 |
| Multipart | Errors: `InvalidPart`, `EntityTooSmall`, `NoSuchUpload`, `InvalidPartOrder` | <span class="mark mark--yes">yes</span> | smoke 8, `MultipartStorageTest` |
| Multipart | `ListParts`/parts storage, part validation (1..10000, ≤5 GiB) | <span class="mark mark--yes">yes</span> | `MultipartRepositoryTest`, `MultipartStorageTest` |
| CORS | `PutBucketCors` (≤100 rules, 64 KB, optional `Content-MD5`), `GetBucketCors` (`NoSuchCORSConfiguration` 404), `DeleteBucketCors` (204), bucket owner only | <span class="mark mark--yes">yes</span> | functional `BucketCorsTest` (aws-sdk-php) and AWS CLI 1.46 against `php -S` + MariaDB 10.11, `CorsConfigurationTest`, `CorsHandlerTest`, `CrossTenantAccessTest`, `OperationResolverTest` |
| CORS | `OPTIONS` preflight (unauthenticated; `AccessForbidden` 403 on no match or no configuration) | <span class="mark mark--yes">yes</span> | functional `BucketCorsTest` (pass, wrong origin, wrong method), curl through Apache 2.4 + `public/.htaccess`, `CorsHandlerTest` |
| CORS | `Access-Control-*` headers on actual responses, errors and presigned requests included | <span class="mark mark--yes">yes</span> | functional `BucketCorsTest` (presigned PUT/GET, 404), Chromium: cross-origin presigned `PUT` + `GET` + `HEAD` with `fetch()`, `ETag` readable |
| Access | Unsigned `GetObject`/`HeadObject` in public folders (console setting, not a bucket policy) | <span class="mark mark--yes">yes</span> | `PublicAccessTest`, `PublicPrefixesTest`, `AdminFileDeletionTest`; curl and a cross-origin `<img>` in Chromium against `php -S` + MariaDB 10.11 |

## Known deviations

| Deviation | Why | Impact |
|---|---|---|
| `CreateBucket` omits AWS's `Location: /bucket` header | PHP forces `header('Location: …')` to a 302 unless the status is already 201/3xx; forcing the code back to 200 afterwards makes LiteSpeed/LSAPI (Hostinger shared hosting) return a bare 500. Observed live; `Response::send()` now sets the status before headers, but a true 200 + Location is not emittable. | None for real clients: aws-cli, boto3 and the AWS SDKs key off the 200 status and do not read this header. |

## CORS notes

- CORS applies to the S3 API only. `/_admin` and `/_console` never send `Access-Control-*`
  headers and never answer a preflight.
- Rules are evaluated in order; the first match wins. Origins compare case-sensitively,
  methods exactly (`GET`, `PUT`, `HEAD`, `POST`, `DELETE`), request headers
  case-insensitively. `AllowedOrigin` and `AllowedHeader` may each hold one `*`.
- A rule whose only matching origin is `*` answers `Access-Control-Allow-Origin: *`; any
  other match echoes the request's `Origin` and adds `Access-Control-Allow-Credentials:
  true`, as S3 does.
- The preflight is answered without authentication. It reveals nothing
  beyond whether the bucket's rules admit the request, which is S3's behaviour too.
- Not yet verified in Firefox or Safari: the browser proof above ran in Chromium only.
  The wire behaviour they depend on (preflight answer, exposed `ETag`) is the same.
- Some hosts answer `OPTIONS` themselves before PHP runs. Apache 2.4 with the shipped
  `public/.htaccess` passes it to `index.php`; check yours with the `curl -X OPTIONS`
  command in [Usage](usage.md#browser-uploads-cors).

## Remaining queue

| Item | Notes |
|---|---|
| Checksum headers (`x-amz-checksum-*`) | not implemented |
| Conditional requests (`If-Match`/`If-None-Match`/`If-Modified-Since`) | not implemented |
| `CopyObject` e2e proof | implemented + routed; needs smoke/unit coverage |
| Python suite (`boto3`) | planned second client |
| rclone / AWS CLI smoke docs | planned |
| SDK support-matrix CI test | planned (PHP suite exists in smoke) |

## Conventions worth keeping

- Composite ETag: `md5(concat(hex2bin(part_etags)))` + `-{count}` — matches AWS.
- `aws-chunked` is stripped from stored `Content-Encoding` after decode (S3 behavior).
- Presigned clients must never rewrite `X-Amz-*` params after signing; the server
  re-canonicalizes the query instead (sort + RFC 3986).
- Multipart part staging lives at `{data}/parts/{uploadId}/{partNumber}` and is purged by
  `cli/php-s3.php gc` after the 7-day TTL.
