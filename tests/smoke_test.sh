#!/bin/bash
# tests/smoke_test.sh: the whole stack on this machine (Docker), checked end to end through HTTPS
# (Caddy, local CA), then removed. Uses its own copy of the project (tests/.work).
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$ROOT/tests/.work"
DOMAIN=s3.r2s.test
PORT=18443
FAILS=0
ok() { echo "OK   $*"; }
ko() { echo "FAIL $*"; FAILS=$((FAILS + 1)); }
check() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$name"; else ko "$name"; fi; }

cleanup() {
  (cd "$WORK" 2>/dev/null && docker compose -p r2stest --profile https --profile backup down -v --remove-orphans >/dev/null 2>&1)
  docker run --rm -v "$ROOT/tests":/t alpine rm -rf /t/.work >/dev/null 2>&1
}
[ -n "${KEEP:-}" ] || trap cleanup EXIT   # KEEP=1: the stack left for inspection
cleanup
mkdir -p "$WORK" && cp -r "$ROOT"/{docker-compose.yml,garage,caddy,scripts} "$WORK/"
cat > "$WORK/.env" <<ENV
S3_DOMAIN=$DOMAIN
CADDY_TLS=internal
COMPOSE_PROFILES=https
COMPOSE_PROJECT_NAME=r2stest
PUBLISH_HTTP=127.0.0.1:18080
PUBLISH_HTTPS=127.0.0.1:$PORT
GARAGE_RPC_SECRET=$(openssl rand -hex 32)
GARAGE_ADMIN_TOKEN=$(openssl rand -hex 32)
GARAGE_METRICS_TOKEN=$(openssl rand -hex 32)
DATA_DIR=./storage/data
META_DIR=./storage/meta
CAPACITY=10G
RESTIC_REPOSITORY=/backups
RESTIC_PASSWORD=$(openssl rand -hex 16)
BACKUP_LOCAL_DIR=./backups
ENV
cd "$WORK"
R2S="$WORK/scripts/r2s"

echo "== start"
docker compose up -d >/dev/null 2>&1 || { docker compose up -d; exit 1; }
for i in $(seq 1 30); do docker compose exec -T garage /garage status </dev/null >/dev/null 2>&1 && break; sleep 1; done
check "setup: layout" "$R2S" setup
check "health (admin API)" "$R2S" health

echo "== keys, buckets, rights"
KEYINFO="$("$R2S" key create app-key)"
KEY_ID="$(awk -F': *' '/Key ID/{print $2}' <<<"$KEYINFO")"; SECRET="$(awk -F': *' '/Secret key/{print $2}' <<<"$KEYINFO")"
[ -n "$KEY_ID" ] && [ -n "$SECRET" ] && ok "key created" || ko "key created"
check "bucket with a 30 MB quota" "$R2S" bucket create media --max-size 30MB
check "grant read write" "$R2S" grant media app-key

# S3 client: AWS CLI through Caddy (HTTPS, path style), the domain resolved to this machine
aws_() {
  docker run --rm -i --network host --add-host "$DOMAIN:127.0.0.1" -v "$WORK":/w -w /w \
    -e AWS_ACCESS_KEY_ID="$KEY_ID" -e AWS_SECRET_ACCESS_KEY="$SECRET" -e AWS_DEFAULT_REGION=garage \
    amazon/aws-cli:2.27.50 --endpoint-url "https://$DOMAIN:$PORT" --no-verify-ssl "$@" 2>/dev/null
}

echo "== objects through HTTPS"
head -c 2000000 /dev/urandom > small.bin
head -c 20000000 /dev/urandom > big.bin
check "put object (2 MB)" aws_ s3 cp small.bin s3://media/videos/small.bin
check "multipart upload (20 MB)" aws_ s3 cp big.bin s3://media/videos/big.bin
aws_ s3 cp s3://media/videos/big.bin back.bin >/dev/null && cmp -s big.bin back.bin && ok "download: same bytes" || ko "download: same bytes"
LISTING="$(aws_ s3 ls s3://media/videos/)"
grep -q big.bin <<<"$LISTING" && grep -q small.bin <<<"$LISTING" && ok "listing" || ko "listing"

URL="$(aws_ s3 presign s3://media/videos/small.bin --expires-in 600)"
CURL=(curl -sk --resolve "$DOMAIN:$PORT:127.0.0.1")
[ "$("${CURL[@]}" -o got.bin -w '%{http_code}' "$URL")" = 200 ] && cmp -s small.bin got.bin && ok "presigned URL (no credentials)" || ko "presigned URL"
[ "$("${CURL[@]}" -o /dev/null -w '%{http_code}' -H 'Range: bytes=0-99' "$URL")" = 206 ] && ok "range request (206)" || ko "range request"
[ "$("${CURL[@]}" -o /dev/null -w '%{http_code}' "https://$DOMAIN:$PORT/media/videos/small.bin")" = 403 ] && ok "anonymous access refused" || ko "anonymous access refused"

echo "== CORS (browsers of the app)"
check "cors set" "$R2S" cors media https://app.example.com
PREFLIGHT="$("${CURL[@]}" -i -X OPTIONS -H 'Origin: https://app.example.com' -H 'Access-Control-Request-Method: GET' "https://$DOMAIN:$PORT/media/videos/small.bin")"
grep -qi "access-control-allow-origin: https://app.example.com" <<<"$PREFLIGHT" && ok "CORS preflight allowed" || ko "CORS preflight"

echo "== quota"
head -c 15000000 /dev/urandom > over.bin
aws_ s3 cp over.bin s3://media/over.bin >/dev/null && ko "quota exceeded: refused" || ok "quota exceeded: upload refused"

echo "== restart: data kept"
docker compose restart garage >/dev/null 2>&1; sleep 4
aws_ s3 cp s3://media/videos/small.bin after.bin >/dev/null && cmp -s small.bin after.bin && ok "after restart: object read" || ko "after restart"

echo "== backup"
"$R2S" backup >backup.log 2>&1 && ok "backup (restic: metadata snapshot + data)" || { ko "backup"; tail -5 backup.log; }
"$R2S" backup >>backup.log 2>&1 && ok "second backup (incremental)" || ko "second backup"
SNAPS="$("$R2S" backups 2>/dev/null | grep -c r2-storage)"
[ "$SNAPS" -ge 2 ] && ok "backups listed ($SNAPS)" || ko "backups listed ($SNAPS)"
# Restore check: the backup holds a metadata snapshot and the data blocks
docker compose run --rm -T --entrypoint sh backup -c 'restic restore latest --target /tmp/r >/dev/null && ls /tmp/r/source/meta/snapshots/*/ | grep -q . && [ -f /tmp/r/source/meta/node_key ] && [ ! -e /tmp/r/source/meta/db.lmdb ] && find /tmp/r/source/data -type f | grep -q .' </dev/null >/dev/null 2>&1 \
  && ok "restore: metadata snapshot and data blocks" || ko "restore"

echo "== disaster: storage wiped, restored from the backup (docs/operations.md)"
docker compose stop garage >/dev/null 2>&1
docker run --rm -v "$WORK/storage":/s alpine sh -c 'rm -rf /s/data /s/meta && mkdir -p /s/data /s/meta'
docker compose run --rm -T --entrypoint sh -v "$WORK/storage":/restore backup -c '
  restic restore latest --target /tmp/r >/dev/null &&
  cp -a /tmp/r/source/data/. /restore/data/ &&
  cp -a /tmp/r/source/meta/. /restore/meta/ &&
  last=$(ls -1d /tmp/r/source/meta/snapshots/*/ | sort | tail -1) &&
  mkdir -p /restore/meta/db.lmdb && cp -a "${last}db.lmdb" /restore/meta/db.lmdb/data.mdb' </dev/null >restore.log 2>&1 || { ko "restore copy"; tail -5 restore.log; }
docker compose start garage >/dev/null 2>&1; sleep 5
aws_ s3 cp s3://media/videos/big.bin restored.bin >/dev/null && cmp -s big.bin restored.bin \
  && ok "after restore: 20 MB object read back, same bytes" || { ko "after restore: object read"; cat restore.log; docker compose logs --tail 15 garage; }
"$R2S" bucket list 2>/dev/null | grep -q media && ok "after restore: buckets and keys back" || ko "after restore: buckets"

echo "== engine integration"
"$R2S" engine-env media app-key | grep -q "^PLATFORM_BUCKET_ENDPOINT=https://$DOMAIN" && ok "engine-env lines" || ko "engine-env lines"

echo; echo "$FAILS failure(s)"
exit $FAILS
