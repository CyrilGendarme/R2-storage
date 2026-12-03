#!/bin/bash
# Local integration test for the cPanel PHP API. Requires PHP CLI and curl.
set -euo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)"
command -v php >/dev/null 2>&1 || { echo "PHP CLI is required for this test." >&2; exit 77; }
command -v curl >/dev/null 2>&1 || { echo "curl is required for this test." >&2; exit 77; }

WORK="$(mktemp -d)"
TOKEN=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef
ACCESS_KEY_ID=test-access-key
SECRET_ACCESS_KEY=abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789
PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1); fclose($s);')"
SERVER_PID=""
cleanup() {
  if [[ -n "$SERVER_PID" ]]; then
    kill "$SERVER_PID" 2>/dev/null || true
  fi
  rm -rf "$WORK"
}
trap cleanup EXIT

mkdir "$WORK/docroot" "$WORK/storage"
cp "$ROOT/cpanel/index.php" "$ROOT/cpanel/.htaccess" "$WORK/docroot/"
cat > "$WORK/storage/.r2s-config.php" <<PHP
<?php
return [
    'api_token' => '$TOKEN',
    'api_keys' => [
        '$ACCESS_KEY_ID' => '$SECRET_ACCESS_KEY',
    ],
    'storage_dir' => '$WORK/storage',
    'max_object_bytes' => 1024,
];
PHP
cat > "$WORK/docroot/config.php" <<PHP
<?php
return require '$WORK/storage/.r2s-config.php';
PHP
cat > "$WORK/router.php" <<'PHP'
<?php
if (isset($_SERVER['HTTP_X_TEST_CLEAR_HTTPS'])) {
    unset($_SERVER['HTTPS']);
} else {
    $_SERVER['HTTPS'] = 'on';
}
require __DIR__ . '/docroot/index.php';
PHP

php -l "$WORK/docroot/index.php"
php -l "$WORK/router.php"
php -S "127.0.0.1:$PORT" -t "$WORK/docroot" "$WORK/router.php" >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do
  if curl -sS "http://127.0.0.1:$PORT/?key=health" -H "Authorization: Bearer $TOKEN" >/dev/null 2>&1; then
    break
  fi
  sleep 0.1
done
BASE="http://127.0.0.1:$PORT/?key=folder%2Fobject.bin"

status() {
  curl -sS -o "$WORK/response" -w '%{http_code}' "$@"
}
expect_status() {
  local expected="$1"
  shift
  local actual
  actual="$(status "$@")"
  [[ "$actual" == "$expected" ]] || {
    cat "$WORK/server.log" >&2
    echo "Expected HTTP $expected, got $actual: $(cat "$WORK/response")" >&2
    exit 1
  }
}

expect_status 403 -H 'X-Test-Clear-Https: 1' "$BASE"

sign_request() {
  local method="$1"
  local url="$2"
  local payload_file="${3:-}"
  local range="${4:-}"
  local date_value="${5:-$(date -u +%Y%m%dT%H%M%SZ)}"
  local payload_hash request_target host range_field canonical
  if [[ -n "$payload_file" ]]; then
    payload_hash="$(php -r 'echo hash_file("sha256", $argv[1]);' "$payload_file")"
  else
    payload_hash="$(php -r 'echo hash("sha256", "");')"
  fi
  request_target="$(php -r '$u=parse_url($argv[1]); echo ($u["path"] ?? "/").(isset($u["query"]) ? "?".$u["query"] : "");' "$url")"
  host="$(php -r '$u=parse_url($argv[1]); echo $u["host"].(isset($u["port"]) ? ":".$u["port"] : "");' "$url")"
  range_field="$range"
  [[ -n "$range_field" ]] || range_field=-
  canonical="$(printf '%s\n' "$method" "$request_target" "$host" "$date_value" "$payload_hash" "$range_field")"
  SIGNED_HEADERS=(
    -H "Authorization: R2S-HMAC-SHA256 Credential=$ACCESS_KEY_ID, Signature=$(php -r 'echo hash_hmac("sha256", $argv[1], $argv[2]);' "$canonical" "$SECRET_ACCESS_KEY")"
    -H "X-R2S-Date: $date_value"
    -H "X-R2S-Content-SHA256: $payload_hash"
  )
  [[ -z "$range" ]] || SIGNED_HEADERS+=(-H "Range: $range")
}

expect_status 401 -X PUT --data-binary 'unauthorized' "$BASE"
expect_status 401 -H 'Authorization: Bearer wrong' "$BASE"
expect_status 201 -X PUT -H "Authorization: Bearer $TOKEN" --data-binary '0123456789' "$BASE"
expect_status 200 -H "Authorization: Bearer $TOKEN" "$BASE"
printf '0123456789' > "$WORK/expected"
cmp "$WORK/expected" "$WORK/response"
expect_status 200 -I -H "Authorization: Bearer $TOKEN" "$BASE"
grep -qi '^Content-Length: 10' "$WORK/response"
sign_request GET "$BASE" '' 'bytes=2-5'
expect_status 206 "${SIGNED_HEADERS[@]}" "$BASE"
printf '2345' > "$WORK/expected"
cmp "$WORK/expected" "$WORK/response"
sign_request GET "$BASE"
SIGNED_HEADERS[1]="Authorization: R2S-HMAC-SHA256 Credential=$ACCESS_KEY_ID, Signature=$(printf '%064d' 0)"
expect_status 401 "${SIGNED_HEADERS[@]}" "$BASE"
expect_status 416 -H "Authorization: Bearer $TOKEN" -H 'Range: bytes=100-200' "$BASE"
printf '0123456789' > "$WORK/payload"
sign_request PUT "$BASE" "$WORK/payload"
expect_status 201 "${SIGNED_HEADERS[@]}" -X PUT --data-binary "@$WORK/payload" "$BASE"
expect_status 200 -H "Authorization: Bearer $TOKEN" "$BASE"
cmp "$WORK/payload" "$WORK/response"
printf original > "$WORK/signed-payload"
sign_request PUT "$BASE" "$WORK/signed-payload"
expect_status 400 "${SIGNED_HEADERS[@]}" -X PUT --data-binary tampered "$BASE"
printf '%01025d' 0 > "$WORK/oversized"
sign_request PUT "http://127.0.0.1:$PORT/?key=too-large" "$WORK/oversized"
expect_status 413 "${SIGNED_HEADERS[@]}" -X PUT --data-binary "@$WORK/oversized" \
  "http://127.0.0.1:$PORT/?key=too-large"
sign_request DELETE "$BASE"
expect_status 204 "${SIGNED_HEADERS[@]}" -X DELETE "$BASE"
expect_status 404 -H "Authorization: Bearer $TOKEN" "$BASE"
sign_request PUT "http://127.0.0.1:$PORT/?key=empty-object"
expect_status 201 "${SIGNED_HEADERS[@]}" -X PUT --data-binary '' \
  "http://127.0.0.1:$PORT/?key=empty-object"
sign_request GET "http://127.0.0.1:$PORT/?key=empty-object"
expect_status 200 "${SIGNED_HEADERS[@]}" "http://127.0.0.1:$PORT/?key=empty-object"
[[ ! -s "$WORK/response" ]]
sign_request GET "$BASE" '' '' '20000101T000000Z'
expect_status 401 "${SIGNED_HEADERS[@]}" "$BASE"

# Chunked uploads
UP=0123456789abcdef0123456789abcdef
CHUNKED="http://127.0.0.1:$PORT/?key=chunked%2Fobject.bin"
AUTH=(-H "Authorization: Bearer $TOKEN")
expect_status 400 "${AUTH[@]}" -X PUT --data-binary 'x' "$CHUNKED&upload=not-hex&offset=0"
expect_status 400 "${AUTH[@]}" -X PUT --data-binary 'x' "$CHUNKED&upload=$UP"
expect_status 405 "${AUTH[@]}" -X POST "$CHUNKED"
expect_status 204 "${AUTH[@]}" -X PUT --data-binary 'abc' "$CHUNKED&upload=$UP&offset=0"
expect_status 409 "${AUTH[@]}" -X PUT --data-binary 'zzz' "$CHUNKED&upload=$UP&offset=9"
expect_status 204 "${AUTH[@]}" -X PUT --data-binary 'XXXX' "$CHUNKED&upload=$UP&offset=3"
# The last part sent again (a retry): it replaces what was there
expect_status 204 "${AUTH[@]}" -X PUT --data-binary 'def' "$CHUNKED&upload=$UP&offset=3"
expect_status 404 "${AUTH[@]}" "$CHUNKED"
expect_status 409 "${AUTH[@]}" -X POST "$CHUNKED&upload=$UP&size=7"
printf '%01020d' 0 > "$WORK/part"
expect_status 413 "${AUTH[@]}" -X PUT --data-binary "@$WORK/part" "$CHUNKED&upload=$UP&offset=6"
printf 'ghi' > "$WORK/part"
sign_request PUT "$CHUNKED&upload=$UP&offset=6" "$WORK/part"
expect_status 204 "${SIGNED_HEADERS[@]}" -X PUT --data-binary "@$WORK/part" "$CHUNKED&upload=$UP&offset=6"
sign_request POST "$CHUNKED&upload=$UP&size=9"
expect_status 201 "${SIGNED_HEADERS[@]}" -X POST "$CHUNKED&upload=$UP&size=9"
expect_status 200 "${AUTH[@]}" "$CHUNKED"
printf 'abcdefghi' > "$WORK/expected"
cmp "$WORK/expected" "$WORK/response"
expect_status 404 "${AUTH[@]}" -X POST "$CHUNKED&upload=$UP&size=9"
expect_status 204 "${AUTH[@]}" -X PUT --data-binary 'abc' "$CHUNKED&upload=$UP&offset=0"
expect_status 204 "${AUTH[@]}" -X DELETE "$CHUNKED&upload=$UP"
expect_status 404 "${AUTH[@]}" -X POST "$CHUNKED&upload=$UP&size=3"
expect_status 200 "${AUTH[@]}" "$CHUNKED"
cmp "$WORK/expected" "$WORK/response"
[[ -z "$(find "$WORK/storage/.r2s-tmp" -type f)" ]]

echo "cPanel API tests passed."
