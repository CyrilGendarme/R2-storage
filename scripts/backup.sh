#!/bin/sh
# scripts/backup.sh: run in the `backup` container (restic image) by `scripts/r2s backup`.
#
# Backed up: the metadata folder (the node's identity node_key, the cluster layout, peers...)
# without its live database file, the database's snapshots (consistent copies Garage makes:
# metadata_auto_snapshot_interval, and one taken right before by r2s backup), and the data
# blocks (immutable files, safe to copy while Garage runs). Never the live database (it would
# be inconsistent: Garage writes it).
# Restore: docs/operations.md.
set -eu

[ -n "${RESTIC_PASSWORD:-}" ] || { echo "RESTIC_PASSWORD missing" >&2; exit 1; }
[ -d /source/meta/snapshots ] || { echo "No metadata snapshot yet (r2s backup takes one)" >&2; exit 1; }

# Repository made on the first backup
restic cat config >/dev/null 2>&1 || restic init

restic backup --tag r2s --host r2-storage --exclude /source/meta/db.lmdb --exclude /source/meta/db.sqlite \
  /source/meta /source/data
restic forget --prune --tag r2s --host r2-storage \
  --keep-daily "${KEEP_DAILY:-7}" --keep-weekly "${KEEP_WEEKLY:-4}" --keep-monthly "${KEEP_MONTHLY:-6}"
# Light integrity check of the repository (its structure, not every byte)
restic check
