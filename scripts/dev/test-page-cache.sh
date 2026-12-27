#!/usr/bin/env bash
# Run from the repo root against the running development stack with the updated drop-in installed.
# Usage: bash scripts/dev/test-page-cache.sh [base-url]     (or BASE=... in the environment)
set -uo pipefail
BASE="${1:-${BASE:-http://localhost:8080}}"
BASE="${BASE%/}"
PASS=0; FAIL=0; WARN=0
ok()   { PASS=$((PASS+1)); printf '  \033[32mPASS\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \033[31mFAIL\033[0m %s\n' "$1"; }
warn() { WARN=$((WARN+1)); printf '  \033[33mWARN\033[0m %s\n' "$1"; }
finish() {
  printf '\nResult: %d passed, %d failed, %d warnings\n' "$PASS" "$FAIL" "$WARN"
  exit "$FAIL"
}

TEST_TMP="$(mktemp -d)" || exit 1
trap 'rm -f -- "$TEST_TMP/headers" "$TEST_TMP/body"; rmdir -- "$TEST_TMP"' EXIT
wpcli() { MSYS_NO_PATHCONV=1 docker compose run --rm -T wpcli wp "$@"; }
redis_cli() {
  MSYS_NO_PATHCONV=1 docker compose exec -T redis sh -c \
    'REDISCLI_AUTH="$REDIS_PASSWORD" exec redis-cli --raw -n 1 "$@"' sh "$@" | tr -d '\r'
}
request() {
  local path="$1"
  shift
  : > "$TEST_TMP/headers"
  : > "$TEST_TMP/body"
  if ! CODE="$(env -u MSYS_NO_PATHCONV curl -q -sS --http1.1 --max-time 15 -D "$TEST_TMP/headers" -o "$TEST_TMP/body" \
      -w '%{http_code}' "$@" "$BASE$path")"; then
    bad "curl failed for $path"
    return 1
  fi
}
header() {
  awk -v name="$1" '
    { sub(/\r$/, "") }
    index(tolower($0), name ":") == 1 {
      sub(/^[^:]+:[ \t]*/, "")
      sub(/[ \t]*$/, "")
      print
    }
  ' "$TEST_TMP/headers"
}
body_hash() {
  local sum
  sum="$(sha256sum < "$TEST_TMP/body")" && printf '%s\n' "${sum%% *}"
}
expect_cache() {
  local expected="$1" path="$2" cache
  shift 2
  request "$path" "$@" || return
  cache="$(header x-nova-cache)"
  if [[ "$CODE" == 200 && "$cache" == "$expected" ]]; then
    ok "$path → 200 $expected"
  else
    bad "$path → $CODE ${cache:-missing X-Nova-Cache}, expected 200 $expected"
  fi
}
check_variant() {
  local accept="$1" expected="$2" label="${1:-no Accept-Encoding}" actual bytes length vary
  request / --ignore-content-length -H 'Connection: close' -H "Accept-Encoding: $accept" || return
  actual="$(header content-encoding)"
  if [[ "$CODE" == 200 && "$(header x-nova-cache)" == HIT && "$actual" == "$expected" ]]; then
    ok "$label → HIT (${expected:-identity})"
  else
    bad "$label → $CODE $(header x-nova-cache) (${actual:-identity}), expected HIT (${expected:-identity})"
  fi
  vary="$(header vary)"
  length="$(header content-length)"
  bytes="$(wc -c < "$TEST_TMP/body")"
  # Apache appends request headers its own expressions read (X-Forwarded-Proto for HSTS) to Vary.
  if [[ ",${vary,,}," == *,accept-encoding,* && "$length" =~ ^[0-9]+$ ]] && (( length == bytes && bytes > 0 )); then
    ok "$label has one Vary value and Content-Length matches $bytes received bytes"
  else
    bad "$label has Vary '$vary', Content-Length '$length' and $bytes received bytes"
  fi
  request / --compressed -H "Accept-Encoding: $accept" || return
  if [[ "$CODE" == 200 && "$(header x-nova-cache)" == HIT && -n "$BASE_HASH" && "$(body_hash)" == "$BASE_HASH" ]]; then
    ok "$label decodes to the same HTML"
  else
    bad "$label decoded response differs from the original HTML"
  fi
}

# Requests go to $BASE; purges and Redis reads go to the compose project of this shell. They must be
# the same site: against another one the purge has no effect and the results mean nothing.
site_url="$(wpcli option get home 2>/dev/null | tr -d '\r' | tail -n 1)"
if [[ "${site_url%/}" != "$BASE" ]]; then
  printf 'The compose project of this shell serves "%s", not %s.\nRun: bash scripts/dev/test-page-cache.sh %s\n' \
    "$site_url" "$BASE" "${site_url:-<site-url>}" >&2
  exit 99
fi

echo "== Cold and warm requests"
if ! wpcli nova cache purge; then
  bad "initial cache purge failed"
  finish
fi
expect_cache MISS /
BASE_HASH="$(body_hash)"
expect_cache HIT /
IDENTITY_ETAG="$(header etag)"
CSP="$(header content-security-policy)"
CSP_REPORT_ONLY="$(header content-security-policy-report-only)"

echo "== Stored encodings and response headers"
BROTLI=''
case "$(MSYS_NO_PATHCONV=1 docker compose exec -T wordpress php -r 'echo function_exists("brotli_compress") ? "yes" : "no";' | tr -d '\r')" in
  yes) BROTLI=br ;;
  no)  warn "Brotli extension unavailable; checking gzip and identity fallbacks" ;;
  *)   bad "could not determine Brotli availability in the WordPress container" ;;
esac
check_variant br "$BROTLI"
BROTLI_ETAG="$(header etag)"
check_variant gzip gzip
GZIP_ETAG="$(header etag)"
check_variant '' ''
check_variant identity ''
check_variant 'br;q=0, gzip' gzip
check_variant 'gzip;q=0' ''
check_variant '*' "${BROTLI:-gzip}"
check_variant ';;,q=x' ''
check_variant 'X-GZIP;Q=0.5' gzip
check_variant 'gzip;q=0, *;q=0.5' "$BROTLI"
check_variant 'br;q=0.2, gzip;q=1' "${BROTLI:-gzip}"
check_variant 'gzip, br;q=broken' ''

echo "== Conditional GET and HEAD"
identity_tag="\"${BASE_HASH:0:16}\""
if [[ -n "$BASE_HASH" && "$IDENTITY_ETAG" == "$identity_tag" && "$GZIP_ETAG" == "\"${BASE_HASH:0:16}-gz\"" ]] &&
  [[ ( "$BROTLI" == br && "$BROTLI_ETAG" == "\"${BASE_HASH:0:16}-br\"" ) ||
     ( -z "$BROTLI" && "$BROTLI_ETAG" == "$IDENTITY_ETAG" ) ]]; then
  ok "ETags match the HTML digest and the selected representations"
else
  bad "unexpected ETags for identity, gzip or br"
fi

for validator in "$GZIP_ETAG" "W/$GZIP_ETAG" "\"other,tag\", W/$GZIP_ETAG" '*'; do
  request / -H 'Accept-Encoding: gzip' -H "If-None-Match: $validator" || continue
  vary="$(header vary)"
  if [[ "$CODE" == 304 && ! -s "$TEST_TMP/body" && "$(header x-nova-cache)" == HIT &&
        "$(header etag)" == "$GZIP_ETAG" && ",${vary,,}," == *,accept-encoding,* && "$(header cache-control)" == no-cache &&
        "$(header content-security-policy)" == "$CSP" && "$(header content-security-policy-report-only)" == "$CSP_REPORT_ONLY" ]]; then
    ok "If-None-Match $validator → 304 with cache and CSP headers and an empty body"
  else
    bad "If-None-Match $validator did not return the expected 304 response"
  fi
done
expect_cache HIT / -H 'Accept-Encoding: gzip' -H 'If-None-Match: "other"'
expect_cache HIT / -H 'Accept-Encoding: gzip' -H "If-None-Match: $IDENTITY_ETAG"
GZIP_LENGTH="$(header content-length)"

# Send HEAD as the method so curl still reports any bytes the server sends before closing.
if request / --request HEAD --ignore-content-length -H 'Connection: close' -H 'Accept-Encoding: gzip'; then
  if [[ "$CODE" == 200 && ! -s "$TEST_TMP/body" && "$(header x-nova-cache)" == HIT &&
        "$(header content-encoding)" == gzip && "$(header content-length)" == "$GZIP_LENGTH" &&
        "$(header etag)" == "$GZIP_ETAG" ]]; then
    ok "HEAD returns the gzip representation headers and an empty body"
  else
    bad "HEAD did not return the expected 200 response"
  fi
fi

echo "== Eligibility and Redis status"
expect_cache BYPASS / -b 'wordpress_logged_in_x=1'
expect_cache HIT '/?utm_source=x'
expect_cache BYPASS '/?x=1'
if status="$(wpcli nova cache status)" && [[ "$status" =~ DB:\ 1\.\ Generation:\ [0-9]+\.\ Approximate\ keys:\ [1-9][0-9]*\. ]]; then
  ok "WP-CLI status counts Redis keys with hash entries"
else
  bad "WP-CLI Redis cache status did not report the expected generation and key count"
fi

echo "== Legacy Redis string migration"
key=''
if [[ "$BASE" =~ ^(https?)://([^/?#]+)$ ]]; then
  scheme="${BASH_REMATCH[1]}"
  host="${BASH_REMATCH[2],,}"
  case "$scheme:$host" in
    http:*:80) host="${host%:80}" ;;
    https:*:443) host="${host%:443}" ;;
  esac
  if generation="$(redis_cli GET nova:pc:gen)" && [[ "$generation" =~ ^[0-9]+$ ]] &&
    digest="$(printf '%s' "$scheme://$host/" | sha256sum)"; then
    key="nova:pc:$generation:${digest%% *}"
  fi
fi
if [[ -z "$key" ]] || [[ "$(redis_cli TYPE "$key")" != hash ]]; then
  warn "could not identify the current homepage cache hash in Redis DB 1; skipping legacy replacement"
else
  # A successful store leaves its fill lock to expire naturally.
  lock_ms="$(redis_cli PTTL "$key:lock")"
  if [[ "$lock_ms" =~ ^[0-9]+$ ]]; then
    sleep "$((lock_ms / 1000 + 1))"
  fi
  if [[ "$(redis_cli SET "$key" 'legacy-cache-entry' EX 120)" == OK ]]; then
    expect_cache MISS / -H 'Accept-Encoding: br, gzip'
    expect_cache HIT / -H 'Accept-Encoding: br, gzip'
    [[ "$(redis_cli TYPE "$key")" == hash ]] && ok "legacy string was replaced with a hash" || bad "Redis key is not a hash after refill"
  else
    bad "could not write legacy string to the homepage cache key"
  fi
fi

echo "== Purge"
if wpcli nova cache purge; then
  expect_cache MISS /
else
  bad "final cache purge failed"
fi
finish
