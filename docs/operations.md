# Operations

## Server

- **Disks.** `DATA_DIR` on the large disk (objects, split in 1 MB blocks), `META_DIR` on an SSD if
  there is one (the metadata database: every request reads it). Give Garage most of the data
  disk (`CAPACITY`, e.g. 900G of 1 TB), not all of it.
- **Firewall.** Open 22, 80, 443 only. 3900 (S3 API) and 3903 (admin) are not published to the
  network (Caddy reaches 3900 inside Docker; 3903 listens on 127.0.0.1); 3901 (between nodes)
  only for a multi-node cluster, to the other nodes only. With ufw:
  `ufw allow OpenSSH && ufw allow 80/tcp && ufw allow 443/tcp && ufw enable`.
- **Secrets.** `.env` (`chmod 600`): the Garage secrets, the backup password. Lost
  `RESTIC_PASSWORD` = unreadable backups: keep a copy elsewhere (password manager).
- **A server with its own nginx** (other sites on 80 / 443): `nginx/s3.conf` instead of Caddy.

## Backups and restore

`scripts/r2s backup` takes a metadata snapshot (`garage meta snapshot`), then restic backs up to
`RESTIC_REPOSITORY` the metadata folder (the node's identity `node_key`, the cluster layout,
peers...) with the database's snapshots, and the data blocks: deduplicated (a daily backup only
sends the new blocks), encrypted, kept `BACKUP_KEEP_*` (7 daily, 4 weekly, 6 monthly), checked.
The live database file is never copied (inconsistent while Garage writes): its snapshots are.

Restore (a new server, or after a disk loss):

```bash
docker compose stop garage
docker compose run --rm --entrypoint restic backup restore latest --target /backups/restore
# from ./backups/restore/source (or the RESTIC_REPOSITORY's restore folder):
#   data/                          -> DATA_DIR (as is)
#   meta/                          -> META_DIR (as is: node_key, cluster_layout, snapshots...)
#   meta/snapshots/<last>/db.lmdb  -> META_DIR/db.lmdb/data.mdb (a snapshot is the database's
#                                     single file; the live database is a folder holding it)
docker compose start garage
scripts/r2s status && scripts/r2s bucket list
```

Test a restore from time to time (a scratch server): a backup never restored is a hope.

## Three servers

Replication across nodes: each object on three servers, one lost without data loss, reads and
writes going on. On each server: this project, the same `GARAGE_RPC_SECRET`, port 3901 open to the
other two, and in `garage/garage.toml`: `replication_factor = 3`, `rpc_public_addr` = the
server's address (`203.0.113.11:3901`). Then from one server:

```bash
docker compose exec garage /garage node connect <node id>@<address>:3901   # each other node
docker compose exec garage /garage layout assign -z <zone> -c <capacity> <node id>   # each node
docker compose exec garage /garage layout apply --version <n>
```

Zones: one per server (or per data center). Caddy on one or more servers (DNS to them).
Switching an existing single node to 3 copies: the layout change rebalances the data; do it with
fresh backups.

## Upgrades

`GARAGE_VERSION`, `CADDY_VERSION`, `RESTIC_VERSION` in `.env` (pinned versions). Read Garage's
release notes (major versions may need a migration step), back up, then
`docker compose pull && docker compose up -d`.

## Monitoring

- `scripts/r2s health`: `/health` of the admin API (200: the node serves requests)
- Prometheus: `http://127.0.0.1:3903/metrics` with `Authorization: Bearer <GARAGE_METRICS_TOKEN>`
  (requests, errors, latencies, disk, blocks to resync)
- Disk: `scripts/r2s status` (Garage refuses writes when a node is full: watch it)

## Quotas

Per bucket (`scripts/r2s bucket quota <bucket> --max-size 500GB --max-objects 1000000`): an
upload that would exceed it is refused (HTTP 403), reads go on. One bucket per application or
per customer makes quotas and keys independent.
