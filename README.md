# R2-storage

Self-hosted S3-compatible object storage, an alternative to Cloudflare R2 on a server you run:
[Garage](https://garagehq.deuxfleurs.fr/) (S3 API) behind [Caddy](https://caddyserver.com/)
(HTTPS, automatic Let's Encrypt certificates), with an administration script, quotas, CORS and
backups. Docker Compose, one server to start, three for redundancy.

```
 clients (apps, workers, browsers with presigned URLs)
        │ https://s3.example.com/<bucket>/<key>   (S3 API, path style, signature v4)
        ▼
 ┌────────────── server ──────────────┐
 │ Caddy :443 (TLS) ──► Garage :3900   │   admin API / metrics: 127.0.0.1:3903
 │                      meta  (SSD)    │
 │                      data  (disk)   │──► backups (restic): another server / bucket
 └─────────────────────────────────────┘
```

Why Garage: a single light binary (runs on a small VPS), S3 API with presigned URLs, multipart,
ranges, CORS and quotas, data and metadata on separate disks, and replication across nodes when
you add servers. Open source (AGPL-3.0), used unmodified here.

## What it gives

| | |
|---|---|
| S3 API | buckets, objects, multipart uploads, range requests, presigned URLs (works with boto3, the AWS CLI, any S3 SDK) |
| Access | one key per application, read / write / owner rights per bucket |
| Quotas | per bucket, size and object count (an upload over it is refused) |
| CORS | per bucket: the browsers of your apps fetch objects directly |
| HTTPS | Caddy, certificates renewed automatically; or this server's own nginx (`nginx/s3.conf`) |
| Backups | restic: metadata snapshots + data, deduplicated, encrypted, retention policy |
| Monitoring | `/health`, Prometheus `/metrics` (admin API, this machine only) |

## Requirements

- A Linux server with Docker (Docker Engine and its compose plugin) and the disk space you need
  (data on a large disk, metadata ideally on an SSD)
- A domain name for the endpoint (e.g. `s3.example.com`), its DNS A / AAAA record to the server
- Ports 80 and 443 open (Let's Encrypt, then HTTPS)
- Somewhere else for the backups (another server over SFTP, another provider's bucket...)

## Setup

```bash
git clone git@github.com:CyrilGendarme/R2-storage.git && cd R2-storage
cp .env.example .env && chmod 600 .env
# .env: S3_DOMAIN, CADDY_TLS (your e-mail), DATA_DIR / META_DIR (your disks), CAPACITY,
# GARAGE_RPC_SECRET / GARAGE_ADMIN_TOKEN / GARAGE_METRICS_TOKEN (openssl rand -hex 32 each),
# RESTIC_REPOSITORY / RESTIC_PASSWORD (backups)
docker compose up -d
scripts/r2s setup                    # the node's storage layout (CAPACITY), once
scripts/r2s status
```

An application's bucket and key:

```bash
scripts/r2s key create my-app                          # its credentials: printed once, keep them
scripts/r2s bucket create my-app-files --max-size 500GB
scripts/r2s grant my-app-files my-app                  # read + write
scripts/r2s cors my-app-files https://app.example.com  # browsers of the app (presigned URLs)
```

The application then uses: endpoint `https://s3.example.com`, region `garage`, path-style
addressing, its key. For django-celery-batch-runner: [docs/engine-integration.md](docs/engine-integration.md).

Backups, daily (cron of the server's user, from the project folder):

```text
30 3 * * * cd /opt/R2-storage && scripts/r2s backup >> backups.log 2>&1
```

## Daily use

| Command | |
|---|---|
| `scripts/r2s status` | nodes, disk, buckets |
| `scripts/r2s bucket create / quota / list / info / delete` | buckets (delete: empty ones only) |
| `scripts/r2s key create / list / info / secret / delete` | access keys |
| `scripts/r2s grant / revoke <bucket> <key> [read] [write] [owner]` | rights |
| `scripts/r2s cors <bucket> <origin>...` | browsers allowed to fetch objects |
| `scripts/r2s engine-env <bucket> <key>` | the engine's `.env` lines |
| `scripts/r2s backup` / `backups` | back up now / list the backups |
| `scripts/r2s health` | health check |

Operations (firewall, restore, adding servers, upgrades, monitoring): [docs/operations.md](docs/operations.md).

### Restricted cPanel hosting (no Docker)

For a shared cPanel account, the repo also includes a lightweight PHP file API that stores data
in a private directory in the account. It is **not S3/R2 compatible** and cannot be used directly
by an S3 SDK or the engine's `PLATFORM_BUCKET_*` settings; the app must call its HTTP API instead.
Installation, request examples, and limitations: [docs/cpanel-install.md](docs/cpanel-install.md).

## Limits

- **One server = one copy.** A failed disk loses what was stored since the last backup. For
  redundancy, three servers (replication 3): [docs/operations.md](docs/operations.md#three-servers).
- **Path-style URLs only** (`https://s3.example.com/<bucket>/<key>`): virtual-host style
  (`<bucket>.s3.example.com`) would need a wildcard domain and certificate.
- Garage implements the S3 features applications use (objects, multipart, presigned URLs,
  CORS, lifecycle expiration); not versioning, object lock, nor bucket policies (rights are per
  key).

## Tested

`tests/smoke_test.sh` runs the whole stack on a machine with Docker and checks it through HTTPS:
setup, keys and rights, 2 MB and 20 MB (multipart) uploads, download, listing, presigned URL,
range request, anonymous access refused, CORS preflight, quota refusal, restart, two backups,
then a disaster: storage wiped, restored from the backup as `docs/operations.md` says, the 20 MB
object read back identical, buckets and keys back.
