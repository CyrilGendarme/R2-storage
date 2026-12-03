# django-celery-batch-runner

The engine stores the files outside its database in S3-compatible buckets
(`documentation/storage_management.md` of the engine): its **platform bucket** (files from 2 MB,
for every account) and, optionally, an account's own Cloudflare R2 bucket for its files above
100 MB. R2-storage replaces both: the platform bucket points to it, and accounts don't need an R2
bucket (without one, their large files go to the platform bucket too).

## Setup

On the R2-storage server:

```bash
scripts/r2s key create engine
scripts/r2s bucket create engine-files --max-size 900GB
scripts/r2s grant engine-files engine
scripts/r2s cors engine-files https://app.makero.fr     # the front's text previews (fetch)
scripts/r2s engine-env engine-files engine              # lines for the engine's .env
```

On the engine server, in its `.env`: those `PLATFORM_BUCKET_*` lines, replacing the former ones,
without `PLATFORM_BUCKET_LOCAL_ENDPOINT` (Garage of the engine server: no longer used). Then
`docker compose up -d` (the orchestrator copies the settings into the database and tests the
connection within a minute: `get_tenant_storage_settings` gives `platform_storage: true`). Every
worker of the fleet (engine server, o2switch, laptops) reads them from the database: nothing to
change on them.

Files already in the engine server's Garage stay there and keep being read from it while it
runs (each file keeps its bucket). To move them and retire that Garage: copy the bucket
(`rclone sync` from one S3 endpoint to the other, the same keys), then point the engine's former
platform bucket row to the new endpoint (`storage_buckets`: `endpoint_url`, keys) and stop the
`garage` service of the engine.

## What the engine needs from it

- S3 signature v4, region `garage`, path-style URLs: given by `r2s engine-env`
- Presigned GET URLs with range requests (the front plays videos straight from the bucket)
- Multipart uploads (workers upload large outputs in 8 MB parts)
- A key with read + write on its bucket (`r2s grant`), CORS for the front's origin

The cPanel shared-hosting option in [cpanel-install.md](cpanel-install.md) is not an S3 endpoint.
The engine reaches it with its HTTP storage adapter (engine `utils/http_object_storage.py`,
`documentation/storage_management.md` "Shared hosting"):

```
PLATFORM_BUCKET_PROTOCOL=http
PLATFORM_BUCKET_ENDPOINT=https://storage.example.com/
PLATFORM_BUCKET_NAME=engine-files                 # key prefix
PLATFORM_BUCKET_ACCESS_KEY_ID=r2s_...             # key pair (preferred)
PLATFORM_BUCKET_SECRET_ACCESS_KEY=<64 hex>
# or PLATFORM_BUCKET_API_TOKEN=<bearer token>
```

No presigned URLs there: the front downloads these files through the backends. No CORS needed.
Large files: [cpanel-install.md](cpanel-install.md) "Large files".
