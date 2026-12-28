#!/usr/bin/env bash
# Black-box security + cache checks against a running Nova site.
#   bash scripts/security-check.sh [base-url]     (default http://localhost:8080, or BASE=... in the environment)
# Run from the repo root on the host (needs curl + docker compose). Exit code = number of failures.
set -u
BASE="${1:-${BASE:-http://localhost:8080}}"
HOST="$(printf '%s' "$BASE" | sed -E 's#^https?://##; s#/.*##')"
PASS=0; FAIL=0; WARN=0
ok()   { PASS=$((PASS+1)); printf '  \033[32mPASS\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \033[31mFAIL\033[0m %s\n' "$1"; }
warn() { WARN=$((WARN+1)); printf '  \033[33mWARN\033[0m %s\n' "$1"; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
expect_code() { # path allowed-codes(regex) label
  local c; c="$(code "$BASE$1")"
  if [[ "$c" =~ ^($2)$ ]]; then ok "$3 ($1 -> $c)"; else bad "$3 ($1 -> $c, want $2)"; fi
}
wpcli() { MSYS_NO_PATHCONV=1 docker compose run --rm -T wpcli "$@" 2>/dev/null | tr -d '\r'; }

# The HTTP checks go to $BASE, the container checks to the compose project of this shell. They must
# be the same site, or the results look plausible and mean nothing. CHECK_ANY_URL=1 skips this.
if [[ "${CHECK_ANY_URL:-0}" != 1 ]]; then
  site_url="$(wpcli wp option get home | tail -n 1)"
  if [[ "${site_url%/}" != "${BASE%/}" ]]; then
    printf 'The compose project of this shell serves "%s", not %s.\nRun: bash scripts/security-check.sh %s\n' \
      "$site_url" "$BASE" "${site_url:-<site-url>}" >&2
    exit 99
  fi
fi

echo "== Sensitive files"
for p in /wp-config.php /readme.html /license.txt /xmlrpc.php /.env /.git/config /.htaccess \
         /wp-content/debug.log /wp-admin/install.php /wp-admin/setup-config.php /wp-config-sample.php \
         /wp-includes/version.php /wp-admin/includes/file.php /wp-content/themes/nova/functions.php \
         /wp-content/plugins/nova-core/nova-core.php /backup.sql /db.sql.gz /composer.lock; do
  expect_code "$p" '403|404' "blocked"
done
expect_code "/wp-content/uploads/" '403|404' "no directory listing"

echo "== PHP execution in uploads"
docker compose exec -T wordpress sh -c 'mkdir -p /var/www/html/wp-content/uploads/nova-test && echo "<?php echo 7*6;" > /var/www/html/wp-content/uploads/nova-test/x.php && echo "<?php echo 7*6;" > /var/www/html/wp-content/uploads/nova-test/x.php.jpg' >/dev/null 2>&1
body="$(curl -s "$BASE/wp-content/uploads/nova-test/x.php")"
[[ "$body" != *42* ]] && ok "uploads .php not executed" || bad "uploads .php EXECUTED"
body="$(curl -s "$BASE/wp-content/uploads/nova-test/x.php.jpg")"
[[ "$body" != 42 ]] && ok "double extension not executed" || bad "x.php.jpg EXECUTED"
docker compose exec -T wordpress rm -rf /var/www/html/wp-content/uploads/nova-test >/dev/null 2>&1

echo "== Usernames"
expect_code "/?author=1" '403|404' "?author= enumeration"
expect_code "/author/admin/" '404|403' "author archive"
expect_code "/wp-json/wp/v2/users" '401|403|404' "REST users"
expect_code "/?rest_route=/wp/v2/users" '401|403|404' "REST users via rest_route"
expect_code "/wp-sitemap-users-1.xml" '404|403' "users sitemap"
oe="$(curl -s "$BASE/wp-json/oembed/1.0/embed?url=$BASE/")"
[[ "$oe" != *author_name* ]] && ok "oEmbed has no author_name" || bad "oEmbed leaks author_name"

echo "== Login"
lerr="$(curl -s -d 'log=nobody-'$RANDOM'&pwd=wrong&wp-submit=1' -b 'wordpress_test_cookie=WP%20Cookie%20check' "$BASE/wp-login.php")"
if [[ "$lerr" == *"is not registered"* || "$lerr" == *"incorrect"* || "$lerr" == *"ไม่ได้ลงทะเบียน"* ]]; then bad "login error reveals account existence"; else ok "generic login error"; fi
expect_code "/wp-admin/" '302' "wp-admin redirects anonymous users"

echo "== APIs"
jp="$(curl -s "$BASE/wp-json/?_jsonp=evilcb")"
[[ "$jp" != evilcb* && "$jp" != "/**/evilcb"* ]] && ok "REST JSONP disabled" || bad "REST JSONP enabled"
expect_code "/xmlrpc.php" '403|404|405' "XML-RPC"
pid="$(wpcli wp post list --post_type=post --post_status=publish --field=ID --posts_per_page=1)"
cm="$(code -X POST -d "comment=hi&comment_post_ID=${pid:-1}&author=a&email=a@b.co" "$BASE/wp-comments-post.php")"
[[ "$cm" =~ ^(403|405|409|400)$ ]] && ok "comment posting closed ($cm)" || warn "wp-comments-post.php -> $cm (check comments are closed)"
st="$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE/.well-known/security.txt")"
[[ "$st" == 200\ text/plain* ]] && ok "security.txt ($st)" || warn "security.txt -> $st"

echo "== Headers (HTML)"
H="$(curl -s -D - -o /dev/null "$BASE/")"
for h in 'content-security-policy:' 'x-content-type-options: nosniff' 'x-frame-options: sameorigin' 'referrer-policy:' 'permissions-policy:' 'cross-origin-opener-policy: same-origin'; do
  grep -qi "^$h" <<<"$H" && ok "header ${h%%:*}" || bad "missing header ${h%%:*}"
done
grep -qi '^x-powered-by' <<<"$H" && bad "X-Powered-By present" || ok "no X-Powered-By"
srv="$(grep -i '^server:' <<<"$H" | tr -d '\r')"
[[ "$srv" =~ [0-9] ]] && bad "Server header leaks version ($srv)" || ok "Server header has no version"
csp="$(grep -i '^content-security-policy:' <<<"$H")"
[[ "$csp" == *"'unsafe-inline'"*script* || "$csp" == *"script-src 'self' 'unsafe-inline'"* ]] && bad "CSP allows unsafe-inline scripts" || ok "CSP script-src without unsafe-inline"
[[ "$csp" == *"object-src 'none'"* && "$csp" == *"base-uri 'self'"* && "$csp" == *"frame-ancestors 'self'"* ]] && ok "CSP object/base/frame-ancestors" || bad "CSP missing object-src/base-uri/frame-ancestors"
HS="$(curl -s -D - -o /dev/null "$BASE/wp-includes/js/wp-emoji-release.min.js")"
grep -qi '^x-content-type-options' <<<"$HS" && ok "headers on static files" || warn "no security headers on static files"

echo "== Version leaks"
html="$(curl -s "$BASE/")"
ver="$(wpcli wp core version)"
[[ -n "$ver" && "$html" == *"ver=$ver"* ]] && bad "HTML contains ver=$ver" || ok "no WordPress version in asset URLs"
[[ "$html" == *'name="generator"'* ]] && bad "generator meta present" || ok "no generator meta"

echo "== Page cache"
curl -s -o /dev/null "$BASE/en/" ; c1="$(curl -s -D - -o /dev/null "$BASE/en/" | grep -i '^x-nova-cache' | tr -d '\r')"
[[ "$c1" == *HIT* ]] && ok "cache HIT on repeat ($c1)" || warn "no cache HIT on /en/ ($c1)"
hc="$(curl -s -D - -o /dev/null "$BASE/en/" | grep -ci '^content-security-policy:')"
[[ "$hc" == 1 ]] && ok "exactly one CSP header on cached page" || bad "CSP header count on cached page = $hc"
lb="$(curl -s -D - -o /dev/null -b 'wordpress_logged_in_x=1' "$BASE/en/" | grep -i '^x-nova-cache' | tr -d '\r')"
[[ "$lb" != *HIT* ]] && ok "logged-in cookie bypasses cache ($lb)" || bad "logged-in cookie got cached page"
curl -s -o /dev/null -H "Host: evil.example" "$BASE/about/"; curl -s -o /dev/null -H "Host: evil.example" "$BASE/about/"
pois="$(curl -s "$BASE/about/")"
[[ "$pois" != *evil.example* ]] && ok "no host-header cache poisoning" || bad "cache poisoned by Host header"
qs="$(curl -s -D - -o /dev/null "$BASE/en/?nocache=$RANDOM" | grep -i '^x-nova-cache' | tr -d '\r')"
[[ "$qs" != *HIT* ]] && ok "unknown query string not served from cache ($qs)" || bad "query string served from cache"

echo "== Exposure"
for s in db redis; do
  p="$( (docker compose port "$s" 3306 2>/dev/null; docker compose port "$s" 6379 2>/dev/null) | grep -v '^:0$' | tr -d '\r')"
  [[ -z "$p" ]] && ok "$s not published to the host" || bad "$s published: $p"
done
wp_bind="$(docker compose port wordpress 80 2>/dev/null)"
[[ "$wp_bind" == 127.0.0.1:* || "$wp_bind" == "[::1]:"* ]] && ok "web bound to loopback ($wp_bind)" || warn "web bound to $wp_bind"

echo "== Backups"
git check-ignore -q backups/x && git check-ignore -q .env.backup && ok "backups/ and .env.backup are git-ignored" || bad "backups/ or .env.backup NOT git-ignored"
if [[ -n "$(docker compose ps -q --status running backup 2>/dev/null)" ]]; then
  ok "backup container running"
  MSYS_NO_PATHCONV=1 docker compose exec -T backup nova-backup health && ok "last backup succeeded within 36 h" || warn "no successful backup in 36 h (bash scripts/backup.sh logs)"
else
  bad "backup container not running (docker compose up -d backup)"
fi
MSYS_NO_PATHCONV=1 docker compose exec -T wordpress sh -c 'test ! -e /backups && ! touch /var/lib/nova-backup/.w 2>/dev/null' \
  && ok "web container cannot see backups or write backup status" || bad "web container can reach backups or write backup status"

echo "== Request limits and capacity"
big() { head -c 2097152 /dev/zero | curl -s -o /dev/null -w '%{http_code}' --max-time 60 -X POST --data-binary @- "$BASE$1"; }
# PHP still runs for a refused body (with an empty form), so the sign-in page counts it as one failed attempt.
for p in / /wp-login.php /wp-comments-post.php; do
  c="$(big "$p")"; [[ "$c" == 413 ]] && ok "2 MB anonymous POST refused ($p -> 413)" || bad "2 MB anonymous POST accepted ($p -> $c, want 413)"
done
c="$(big /wp-json/nova/v1/csp-report)"; [[ "$c" != 413 ]] && ok "REST API still accepts a 2 MB body ($c)" || bad "REST API refuses a 2 MB body (contact-form attachments would fail)"
for s in wordpress db redis; do
  id="$(docker compose ps -q "$s" 2>/dev/null | head -1)"
  mem="$([[ -n "$id" ]] && docker inspect -f '{{.HostConfig.Memory}}' "$id" 2>/dev/null || echo 0)"
  [[ "${mem:-0}" -gt 0 ]] && ok "$s has a memory limit ($((mem / 1048576)) MB)" || warn "$s has no memory limit"
done
[[ -n "$(docker compose ps -q --status running cron 2>/dev/null)" ]] && ok "cron container running (scheduled tasks)" || bad "cron container not running: scheduled tasks will not run (docker compose up -d cron)"
[[ "$(wpcli wp eval 'echo defined("DISABLE_WP_CRON") && DISABLE_WP_CRON ? 1 : 0;')" == 1 ]] && ok "visitors do not trigger WP-Cron" || warn "DISABLE_WP_CRON is not set"

# Stops, then freezes Redis for a few seconds, so it only runs on request:  CHECK_REDIS_DOWN=1 bash scripts/security-check.sh
if [[ "${CHECK_REDIS_DOWN:-0}" == 1 ]]; then
  echo "== Redis outage (stops Redis for a few seconds)"
  docker compose stop redis >/dev/null 2>&1
  # Visitors keep getting pages (rendered every time); everything that can write waits with a 503.
  r="$(curl -s -o /dev/null -w '%{http_code} %{time_total}' --max-time 30 "$BASE/")"
  secs="${r##* }"
  [[ "${r%% *}" == 200 && "${secs%%.*}" -lt 3 ]] && ok "public page is served without Redis (/ -> $r s)" || bad "public page fails or stalls without Redis (/ -> $r s)"
  for p in /wp-login.php /wp-admin/admin-ajax.php; do
    h="$(curl -s -D - -o /dev/null --max-time 30 "$BASE$p" | tr -d '\r')"
    [[ "$(sed -n '1s/^[^ ]* \([0-9]*\).*/\1/p' <<<"$h")" == 503 ]] && grep -qi '^retry-after: [0-9]' <<<"$h" \
      && ok "writes wait while Redis is down ($p -> 503 with Retry-After)" \
      || bad "expected 503 with Retry-After without Redis ($p -> $(sed -n 1p <<<"$h"))"
  done
  docker compose start redis >/dev/null 2>&1
  for _ in 1 2 3 4 5 6 7 8 9 10; do [[ "$(docker compose exec -T redis redis-cli ping 2>/dev/null | tr -d '\r')" == PONG ]] && break; sleep 1; done

  # A frozen Redis keeps its data. A page view that changes an option meanwhile (here WordPress
  # storing its Additional CSS lookup) must not leave the old value in Redis to be read afterwards.
  wpcli wp eval 'remove_theme_mod( "custom_css_post_id" );' >/dev/null
  docker compose pause redis >/dev/null 2>&1
  curl -s -o /dev/null --max-time 30 "$BASE/"
  docker compose unpause redis >/dev/null 2>&1
  sleep 1
  curl -s -o /dev/null --max-time 30 "$BASE/" # the first request after the freeze empties the object cache
  MSYS_NO_PATHCONV=1 docker compose exec -T wordpress test ! -e /var/www/html/wp-content/.nova-redis-outage && emptied=yes || emptied=no
  for _ in $(seq 1 30); do [[ "$(docker compose ps redis --format '{{.Health}}')" == healthy ]] && break; sleep 2; done # wp-cli waits for it
  same="$(wpcli wp eval 'global $wpdb; $n = "theme_mods_" . get_option( "stylesheet" ); $db = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $n ) ) ); $c = get_option( $n ); echo isset( $db["custom_css_post_id"], $c["custom_css_post_id"] ) ? "same" : "differ";')"
  [[ "$emptied" == yes && "$same" == same ]] && ok "an option changed while Redis was frozen is not read stale afterwards" \
    || bad "stale object cache after a Redis freeze (emptied by the next request: $emptied, database and cache: ${same:-no answer})"
fi

echo "== Login lockout (LoginGuard) — uses 6 bad logins from this IP, then clears"
locks_before="$(wpcli wp eval 'global $wpdb; echo implode( ",", $wpdb->get_col( $wpdb->prepare( "SELECT k FROM {$wpdb->prefix}nova_limits WHERE k LIKE %s", "lg_lock:%" ) ) );')"
last=""
for n in 1 2 3 4 5 6; do
  last="$(curl -s -o /dev/null -w '%{http_code}' -d "log=lockout-test&pwd=bad$n&wp-submit=1" -b 'wordpress_test_cookie=WP%20Cookie%20check' "$BASE/wp-login.php")"
done
[[ "$last" == 429 || "$last" == 403 ]] && ok "IP locked after repeated failures ($last)" || warn "no lockout after 6 failures (last $last)"
# Remove only what this test created: locks that were not there before, and this test's account counter.
MSYS_NO_PATHCONV=1 docker compose run --rm -T -e NOVA_LOCKS_BEFORE="$locks_before" wpcli wp eval '
  global $wpdb;
  $old = array_flip( array_filter( explode( ",", (string) getenv( "NOVA_LOCKS_BEFORE" ) ) ) );
  foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT k FROM {$wpdb->prefix}nova_limits WHERE k LIKE %s", "lg_lock:%" ) ) as $k ) {
    if ( isset( $old[ $k ] ) ) { continue; }
    $h = substr( $k, 8 );
    foreach ( [ "lg_lock:", "lg_fail:", "lg_esc:", "once:lg-lock:", "lg_blocked:" ] as $p ) { \Nova\Core\Support\RateLimiter::reset( $p . $h ); }
  }
  \Nova\Core\Support\RateLimiter::reset( "lg_acct:" . substr( hash_hmac( "sha256", "lockout-test", wp_salt( "nonce" ) ), 0, 32 ) );
' >/dev/null 2>&1

echo
echo "Result: $PASS passed, $FAIL failed, $WARN warnings"
exit "$FAIL"
