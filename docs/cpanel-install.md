# cPanel shared hosting (no Docker)

The normal R2-storage deployment is Garage, a long-running S3 server that needs Docker (or a
supported Linux server where its binary can run). On a restricted shared cPanel account, use the
small PHP API in `cpanel/` instead. It stores files in your account's disk space and is installed
as an ordinary PHP website; it does not need Docker, a daemon, or root access.

## Important: this is not S3 or Cloudflare R2

The PHP service is a private HTTP file API, not an S3-compatible implementation. It supports
authenticated `PUT`, `GET`, `HEAD`, byte-range `GET`, and `DELETE` for a known object key. It does
not implement AWS signatures, buckets, listing, S3 multipart uploads, S3 SDKs, or presigned URLs
(it has its own chunked uploads, see "Large files").
An app configured with `PLATFORM_BUCKET_*` or boto3 will not connect to it unchanged. The app
needs a small HTTP API adapter, and its own database should track object keys.

HTTPS is required. The API accepts either a shared bearer token or a signed access-key/secret-key
pair. Keep either credential on your app's server; never put it in JavaScript, mobile apps, or
public HTML. Have your backend upload, download, and delete objects through this API. This means
large downloads pass through your app server. For direct browser transfers with temporary links,
use the Garage/VPS deployment or a managed S3 provider.

## Install

1. In cPanel, create a dedicated subdomain such as `storage.example.com`. Set its document root
   to a new, empty directory. Enable HTTPS using AutoSSL.
2. Upload this repository outside `public_html` (or to a private directory in your account) and
   extract it. Open cPanel Terminal or connect with SSH, then run:

   ```bash
   bash scripts/cpanel-install "$HOME/public_html/storage-api" "$HOME/private-r2-storage"
   ```

   Replace the first path with the subdomain's actual document root. The installer requires both
   directories to be empty and separate, places objects and credentials outside the website root,
   and prints a bearer token plus an access-key/secret-key pair once. Save the credentials you
   choose in your app's server-side secret settings. Both auth modes are enabled by default. The
   initial maximum object size is 1 GiB.
3. If Terminal/SSH is unavailable, upload `cpanel/index.php` and `cpanel/.htaccess` into the
   empty document root. Create a dedicated empty directory outside the document root in cPanel
   File Manager. Copy `cpanel/config.example.php` there as `.r2s-config.php`, set its storage path,
   replace the example bearer token and/or access key ID and 64-character hexadecimal secret,
   and set permissions so the storage directory is `0700` and only your account can read the
   config (`0600`). Remove either credential mode from the config if you don't intend to use it.
   In the document root, create `config.php` containing only:

   ```php
   <?php
   return require '/home/CPANEL_USER/private-r2-storage/.r2s-config.php';
   ```

   Replace that path with the actual private config path. The private config must not be in the
   website root. Keep the `.htaccess` file: it disables directory indexes and blocks direct
   access to config files.
4. In cPanel's MultiPHP Manager, select PHP 8.1 or later for the subdomain. Confirm that HTTPS
   works and that visiting `https://storage.example.com/config.php` returns 403 (not the PHP
   source). PHP must run as your cPanel account user so it can read the mode-`0600` config and
   mode-`0700` storage directory. If the host ignores `.htaccess`, do not use this deployment
   until support confirms that config files are protected.
5. Test bearer-token auth from a trusted machine:

   ```bash
   export API_TOKEN='YOUR_BEARER_TOKEN'
   curl -sS -X PUT \
     -H "Authorization: Bearer $API_TOKEN" \
     --data-binary @photo.jpg \
     -o /dev/null -w 'upload: HTTP %{http_code}\n' \
     'https://storage.example.com/?key=users/123/photo.jpg'

   curl -fS \
     -H "Authorization: Bearer $API_TOKEN" \
     -o downloaded-photo.jpg \
     'https://storage.example.com/?key=users/123/photo.jpg'

   curl -sS -X DELETE \
     -H "Authorization: Bearer $API_TOKEN" \
     -o /dev/null -w 'delete: HTTP %{http_code}\n' \
     'https://storage.example.com/?key=users/123/photo.jpg'
   ```

   Successful upload returns `201`, download returns `200` (or `206` with a `Range` header),
   and delete returns `204`. The API requires `Content-Length`; ordinary file uploads using
   `curl --data-binary @file` send it.

## Signed access-key/secret-key requests

The key-pair mode uses a request HMAC, not AWS Signature V4. For each request, send:

- `Authorization: R2S-HMAC-SHA256 Credential=<access-key-id>, Signature=<hex>`
- `X-R2S-Date: <UTC timestamp formatted YYYYMMDDTHHMMSSZ>` (must be within 5 minutes)
- `X-R2S-Content-SHA256: <lowercase SHA-256 hex of the exact request body>`; for requests with no
  body, hash the empty string

The signature is the lowercase hexadecimal HMAC-SHA256 of these newline-separated UTF-8 fields,
using the secret access key as the HMAC key:

```text
HTTP method
exact request target (path and query string)
Host header value (including a port, if present)
X-R2S-Date value
X-R2S-Content-SHA256 value
Range header value, or a single hyphen (`-`) when absent
```

For example, the signed target must preserve the exact query encoding and ordering sent by the
client. The payload digest protects uploads from being changed without invalidating the
signature. Calculate a large file's digest before streaming it in the request body. Signed
requests expire after five minutes; use HTTPS and protect both credentials.

A PHP app can construct the headers for a `PUT` like this, then send the same URL and file body:

```php
$method = 'PUT';
$url = 'https://storage.example.com/?key=users%2F123%2Fphoto.jpg';
$accessKeyId = 'YOUR_ACCESS_KEY_ID';
$secretAccessKey = 'YOUR_SECRET_ACCESS_KEY';
$bodyHash = hash_file('sha256', 'photo.jpg');
$date = gmdate('Ymd\THis\Z');
$parts = parse_url($url);
$target = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
$host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
$canonical = implode("\n", [$method, $target, $host, $date, $bodyHash, '-']);
$signature = hash_hmac('sha256', $canonical, $secretAccessKey);
$headers = [
    "Authorization: R2S-HMAC-SHA256 Credential=$accessKeyId, Signature=$signature",
    "X-R2S-Date: $date",
    "X-R2S-Content-SHA256: $bodyHash",
];
```

## Large files (GB)

The host caps what one request may carry (see the measurements below), so large objects are
sent in parts and read in byte ranges, each request staying small:

```text
PUT    /?key=K&upload=ID&offset=N   a part, written at byte N of the upload (N at most the bytes
                                    received so far; a part sent again replaces it and what
                                    followed it). 204, X-R2S-Upload-Size: bytes received
POST   /?key=K&upload=ID&size=S     complete: S must equal the bytes received (409 otherwise);
                                    the object appears at K at once. 201
DELETE /?key=K&upload=ID            abort. 204
GET    /?key=K  + Range: bytes=A-B  a range of the object (206)
```

`ID`: 32 lowercase hex characters chosen by the client. Signed requests sign each call as usual
(the part's own SHA-256). Parts are appended to a temporary file outside the web root; an upload
neither completed nor aborted is removed after a day. `max_object_bytes` applies to the whole
object. The engine's adapter uses parts of 64 MiB (`HTTP_STORAGE_PART_MB`) above that size.

Memory stays low whatever the size (PHP streams 1 MiB chunks). Four layers can still stop a
request (a part, a range, or a whole small object); the API is the only one you set in a file,
PHP is set in cPanel, the web server is the host's.

1. **The API**: `max_object_bytes` in the private `.r2s-config.php` (1 GiB by default). For
   files of a few GB, e.g. 10 GiB:

   ```php
   'max_object_bytes' => 10737418240,
   ```

   Above it: `413` with `{"error": "Object exceeds the configured size limit."}`, before the
   body is stored.
2. **PHP** (cPanel → Software → **MultiPHP INI Editor** → Basic Mode, select the storage
   subdomain's document root; on CloudLinux hosts such as o2switch: **Select PHP Version** /
   "Sélecteur de version PHP" → **Options** tab, which applies to the whole account; or a
   `.user.ini` file in the document root with lines like `max_execution_time = 0`). With
   chunked uploads each request carries at most 64 MiB, so the defaults are usually enough:
   - `max_execution_time`: `0` (or e.g. `3600`). `index.php` calls `set_time_limit(0)`, but a
     host can disable that function: set it here too.
   - `max_input_time`: `-1` (or `3600`).
   - `memory_limit`: leave the default (128M is plenty: nothing is held in memory).
   - `upload_max_filesize` / `post_max_size`: **not used**. They limit `POST` forms; the API
     reads `PUT` bodies from `php://input` (checked: a 40 MB `PUT` passes with
     `post_max_size=8M`). Leave them as they are.
3. **The web server** (Apache / LiteSpeed, PHP-FPM: the host's settings, not in cPanel):
   - request body size: Apache 2.4.54+ defaults `LimitRequestBody` to 1 GiB. Where the host
     allows overriding it, add `LimitRequestBody 0` (unlimited) to the subdomain's `.htaccess`.
     If every request then fails with `500`, the host forbids it: remove the line and ask
     support. LiteSpeed has its own maximum request body size.
   - wall-clock timeouts (PHP-FPM `request_terminate_timeout`, proxy / LiteSpeed timeouts):
     a transfer longer than them is cut, whatever PHP's own limits. At 10 MB/s, 3 GB takes
     5 minutes.
   - ModSecurity: a `403` (the host's HTML error page, not the API's JSON) on large uploads:
     cPanel → Security → **ModSecurity** for the subdomain, or ask support to whitelist it.
4. **The hosting plan**: fair use, inodes, bandwidth (see below).

**Find the limit you hit** with a test that uploads growing sizes and stops at the first failure
(e.g. the engine's large-file test, or `curl -T` of a generated file):

| Symptom | Limit |
|---|---|
| `413` with a JSON `error` | `max_object_bytes` |
| `413` HTML page | web server body size (`LimitRequestBody`, LiteSpeed) |
| fails after the same duration each time (e.g. ~300 s), any size above it | a wall-clock timeout (PHP or web server) |
| `403` HTML page | ModSecurity |
| `500`, the API's error log mentions time | `max_execution_time` |

Measured on o2switch (2026-12-03, default PHP settings): 100 MiB and 500 MiB pass both ways
(about 13 to 23 MB/s up, 9 MB/s down); 1000 MiB in one request is refused by the web server (`413` HTML
page, after about 24 s), below the API's 1 GiB default. Hence the chunked uploads: with parts of
64 MiB, only `max_object_bytes`, the disk and the plan's fair use limit an object's size.
With chunked uploads (same day, `max_execution_time = 0`, `max_input_time = -1`): 1000 MiB and
2000 MiB pass both ways (about 22 to 25 MB/s up, 7 to 8 MB/s down: 2000 MiB takes about 5
minutes to download).

Ask o2switch support for the body size and timeout limits of the account (and whether they can
be raised for the storage subdomain) before relying on multi-GB files. An upload cut short
leaves nothing behind (its temporary file is removed); a client using parts sends only the
failed part again.

## Limits and operations

- The API streams object data to disk, but PHP request timeouts, the web server, account CPU
  limits, and provider policies can still cap uploads and downloads. The 1 GiB API default is
  not a promise that the host accepts files that large. Test gradually and lower or raise
  `max_object_bytes` only within limits confirmed by o2switch.
- “Unlimited storage” is subject to the hosting plan's fair-use terms, inode limits, backups,
  bandwidth, and service restrictions. Confirm that storing application uploads this way is
  allowed. Keep an independent backup; account storage is not a backup.
- Keys are case-sensitive paths such as `users/123/photo.jpg`. Each configured bearer token or
  key pair grants read/write/delete access to every key. Use separate deployments/accounts if
  apps need isolation. There is no object listing endpoint.
- There are no built-in quotas, automatic cleanup, lifecycle rules, or public/presigned links.
  Use the app database to track keys and cleanup, and enforce user authorization in the app.
- The service intentionally does not allow browser CORS access because either auth mode would
  expose credentials to the browser. Do not proxy unauthenticated public downloads through this
  endpoint.

Run the local API checks with `tests/cpanel_api_test.sh` on a machine with PHP CLI and curl.
