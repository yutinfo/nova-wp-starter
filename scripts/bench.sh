#!/usr/bin/env bash
# Server-side latency and throughput of a running Nova site, measured inside the web container
# (so Docker Desktop's network and the browser are not part of the number).
#   bash scripts/bench.sh [requests]        (default 200; run from the repo root on the host)
# Compare two runs on the same machine only. On Docker Desktop the code is a bind mount and
# uncached numbers are 1.5-2x slower than on a Linux server; cache hits are not affected.
set -u
N="${1:-200}"
HOST="${BENCH_HOST:-localhost:8080}"   # must be the site's own host name (the page cache validates it)
in_web() { MSYS_NO_PATHCONV=1 docker compose exec -T wordpress "$@"; }

in_web sh -c 'command -v ab >/dev/null' || { echo "ab (apache2-utils) is missing in the web container"; exit 1; }
single="$(MSYS_NO_PATHCONV=1 docker compose run --rm -T wpcli wp post list --post_type=post --post_status=publish --posts_per_page=1 --field=url 2>/dev/null | tr -d '\r' | sed -E 's#^https?://[^/]+##')"

run() { # label requests concurrency path [extra ab args...]
  local label="$1" n="$2" c="$3" path="$4"; shift 4
  in_web ab -q -n "$n" -c "$c" -H "Host: $HOST" "$@" "http://localhost$path" 2>&1 | awk -v l="$label" -v c="$c" '
    /Requests per second/ {rps=$4} /Non-2xx/ {bad=$3} /Failed requests/ {failed=$3}
    / 50%/ {p50=$2} / 95%/ {p95=$2} / 99%/ {p99=$2}
    END {printf "  %-26s c=%-2s %8.1f req/s   p50 %4s ms   p95 %4s ms   p99 %4s ms   failed=%s non-2xx=%s\n", l, c, rps, p50, p95, p99, failed+0, bad+0}'
}

# Warm OPcache and the object cache before anything is timed.
for _ in 1 2 3 4 5 6; do
  in_web sh -c "curl -s -o /dev/null -H 'Host: $HOST' 'http://localhost/?bench=1'; curl -s -o /dev/null -H 'Host: $HOST' 'http://localhost/wp-login.php'; curl -s -o /dev/null -H 'Host: $HOST' 'http://localhost/'"
done

echo "== Uncached (WordPress renders the page; ?bench=1 bypasses the page cache)"
run "home"                 "$N" 1  "/?bench=1"
run "home, 12 at once"     "$N" 12 "/?bench=1"
[ -n "$single" ] && run "single post"   "$N" 1 "${single}?bench=1"
run "REST posts"           "$N" 1  "/wp-json/wp/v2/posts?per_page=5"
run "sign-in page"         "$N" 1  "/wp-login.php"

echo "== Page cache hit (served before WordPress loads)"
state="$(in_web curl -s -o /dev/null -D - -H "Host: $HOST" http://localhost/ | tr -d '\r' | awk 'tolower($1)=="x-nova-cache:"{print $2}')"
[ "$state" = HIT ] || echo "  note: / answered X-Nova-Cache: ${state:-none}; the numbers below are not cache hits"
run "home, no compression" $((N * 20)) 16 "/"
run "home, gzip"           $((N * 20)) 16 "/" -H "Accept-Encoding: gzip"
run "home, brotli"         $((N * 20)) 16 "/" -H "Accept-Encoding: br"
run "home, 304 revalidate" $((N * 20)) 16 "/" -H "Accept-Encoding: br" -H "If-None-Match: $(in_web curl -s -o /dev/null -D - -H "Host: $HOST" -H 'Accept-Encoding: br' http://localhost/ | tr -d '\r' | awk 'tolower($1)=="etag:"{print $2}')"

echo "  (the 304 line reports its answers as non-2xx: that is the expected result)"

echo "== Memory of the web workers (MB)"
# /proc/<pid>/status is readable without extra privileges. RssAnon = the worker's own memory now,
# VmHWM = its peak including the OPcache pages it shares with every other worker.
in_web sh -c 'for p in $(pgrep apache2); do awk "/^VmHWM:/ {h=\$2} /^RssAnon:/ {a=\$2} END {printf \"%d %d\n\", a/1024, h/1024}" /proc/$p/status 2>/dev/null; done' \
  | sort -n | awk '{a[NR]=$1; if ($2>h) h=$2; s+=$1} END {if (NR) printf "  %d processes: own memory median %d, largest %d, sum %d; highest peak of one worker incl. shared OPcache %d\n", NR, a[int((NR+1)/2)], a[NR], s, h}'
in_web sh -c 'cat /sys/fs/cgroup/memory.peak 2>/dev/null || cat /sys/fs/cgroup/memory/memory.max_usage_in_bytes 2>/dev/null' \
  | awk '{printf "  container peak since start: %d MB\n", $1/1048576}'
