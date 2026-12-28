#!/usr/bin/env bash
# Starts the production override (docker-compose.prod.yml) as a second, isolated compose project on
# this computer and checks what only that override changes: read-only code, production PHP settings,
# HTTPS behind a reverse proxy, and that nobody but the proxy is believed. It needs no domain,
# certificate or real secret: requests go straight to Apache with the headers the reverse proxy on
# the host would send. Nothing leaves this computer. (It caught the production PHP settings being
# overridden by the local ones, and Apache believing any peer that claimed HTTPS.)
#
#   bash scripts/dev/production-smoke-test.sh          install, seed, back up, check, remove
#   KEEP=1 bash scripts/dev/production-smoke-test.sh   leave the copy running
#   docker compose -p novaprod down -v                 remove a copy that was kept
#
# Not for the server itself: the override pins one network range, so a second copy cannot start
# next to the real site. Reuses the database and administrator test values from .env.
# Takes about 5 minutes. Exit code 0 = everything passed.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 2

PROJECT="${PROD_TEST_PROJECT:-novaprod}"
MAIN="$(sed -n 's/^name:[[:space:]]*//p' docker-compose.yml | head -n 1)"
FOLDER="$(basename "$PWD" | tr '[:upper:]' '[:lower:]')"
# Everything below ends in "down -v" on this project: it must never be the real one.
if [[ ! "$PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ || "$PROJECT" == "$MAIN" || "$PROJECT" == "$FOLDER" ]]; then
  echo "PROD_TEST_PROJECT must name a throwaway compose project, not \"${MAIN:-$FOLDER}\"." >&2
  exit 2
fi

export COMPOSE_PROJECT_NAME="$PROJECT" COMPOSE_PROGRESS=quiet
# With the separator named, the same list works on Windows, macOS and Linux.
export COMPOSE_PATH_SEPARATOR=';' COMPOSE_FILE='docker-compose.yml;docker-compose.prod.yml'
export WP_ENV=production FORCE_SSL_ADMIN=true
export WP_PORT="${PROD_TEST_PORT:-8095}"
HOST=nova.test                    # .test never resolves: the site is reachable only as via_proxy does it
SITE="https://$HOST"
ORIGIN="http://localhost:$WP_PORT"
work="$(mktemp -d)" || exit 2
BACKUP_DIR="$(cd "$work" && { pwd -W 2>/dev/null || pwd; })" # Windows form under Git Bash, for Docker
export BACKUP_DIR

dc() { MSYS_NO_PATHCONV=1 docker compose "$@"; }
# The wpcli service reads .env, not this shell, and setup.sh refuses the user "admin" in production.
wpcli() { dc run --rm -T -e WP_URL="$SITE" -e WP_ENV=production -e WP_ADMIN_USER=novaowner wpcli "$@"; }
# A request the way the reverse proxy on the host sends it. On the pinned network the host is the
# gateway (NOVA_PROXY_IP), the only peer Apache believes.
via_proxy() { curl -q -sS --max-time 20 -H "Host: $HOST" -H 'X-Forwarded-Proto: https' -H "X-Forwarded-For: ${CLIENT_IP:-203.0.113.9}" "$@" | tr -d '\r'; }
step() { printf '\n\033[1m==> %s\033[0m\n' "$1"; }
PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); echo "  PASS $1"; }
bad() { FAIL=$((FAIL + 1)); echo "  FAIL $1"; }
code() { sed -n '1s/^[^ ]* \([0-9]*\).*/\1/p' <<<"$1"; }
hdr() { awk -v n="$2" 'index(tolower($0), n ":") == 1 { sub(/^[^:]+:[ \t]*/, ""); print }' <<<"$1"; }

cleanup() {
  if [[ "${KEEP:-0}" == 1 ]]; then
    printf '\nKept: project %s on %s  (remove with: docker compose -p %s down -v; backups in %s)\n' "$PROJECT" "$ORIGIN" "$PROJECT" "$BACKUP_DIR"
    return
  fi
  dc down -v --remove-orphans >/dev/null 2>&1
  rm -rf -- "$work" 2>/dev/null || echo "note: could not remove $work"
}
trap cleanup EXIT

step "empty production stack: project $PROJECT, site $SITE served on $ORIGIN"
dc down -v --remove-orphans >/dev/null 2>&1
# No --wait: the backup container only turns healthy after its first backup, minutes after setup.
dc up -d || { echo "FAIL: the stack did not start (is port $WP_PORT in use, or the production network range taken?)"; exit 1; }

step "scripts/setup.sh in production mode"
wpcli sh /scripts/setup.sh || { echo "FAIL: setup.sh"; exit 1; }

step "demo content"
wpcli wp eval-file /scripts/seed-content.php || { echo "FAIL: seed-content.php"; exit 1; }

step "containers"
ps="$(dc ps --format '{{.Service}}={{.State}}/{{.Health}}' | tr '\n' ' ')"
[[ "$ps" == *"wordpress=running/healthy"* && "$ps" == *"db=running/healthy"* && "$ps" == *"redis=running/healthy"* && "$ps" == *"cron=running"* ]] \
  && ok "web, database, Redis and cron are running" || bad "a service is not running: $ps"
[[ "$ps" != *mailpit* && "$ps" != *phpmyadmin* ]] && ok "local-only services (Mailpit, phpMyAdmin) are not started" || bad "a local-only service is running: $ps"
[[ "$(dc exec -T wordpress apache2ctl -t 2>&1 | tr -d '\r' | tail -n 1)" == "Syntax OK" ]] \
  && ok "Apache configuration with the proxy rules is valid" || bad "Apache configuration error"
ini="$(dc exec -T wordpress php -r 'echo ini_get("session.cookie_secure"), "/", ini_get("opcache.revalidate_freq");' | tr -d '\r')"
[[ "$ini" == 1/60 ]] && ok "production PHP settings win over the local ones (secure session cookie, code re-checked every 60 s)" \
  || bad "production PHP settings are not in effect (session.cookie_secure/opcache.revalidate_freq = $ini, expected 1/60)"
dc exec -T wordpress sh -c 'touch /var/www/html/wp-content/plugins/nova-core/.w 2>/dev/null || touch /var/www/html/wp-content/themes/nova/.w 2>/dev/null' \
  && bad "the web container can write to the plugin or theme code" || ok "plugin and theme code are read-only in the web container"
dc exec -T wordpress sh -c 'd=/var/www/html/wp-content/uploads; touch "$d/.w" && rm "$d/.w"' \
  && ok "uploads stay writable" || bad "uploads are not writable"

step "WordPress"
info="$(wpcli sh -c 'wp eval "echo wp_get_environment_type();"; echo; wp option get blog_public; wp option get home; wp plugin is-active query-monitor && echo qm-on || echo qm-off; wp user get novaowner --field=roles; wp eval "echo FORCE_SSL_ADMIN ? \"ssl-admin\" : \"no-ssl-admin\";"' 2>/dev/null | tr -d '\r' | tr '\n' ' ')"
[[ "$info" == "production 1 $SITE qm-off administrator ssl-admin"* ]] \
  && ok "production mode: indexing on, Query Monitor off, administrator is not \"admin\", wp-admin over HTTPS only" || bad "unexpected state: $info"

step "requests the way the reverse proxy sends them"
h="$(via_proxy -D - -o "$work/home.html" "$ORIGIN/")"
[[ "$(code "$h")" == 200 ]] && ok "home page 200 over forwarded HTTPS" || bad "home page: $(sed -n 1p <<<"$h")"
[[ -n "$(hdr "$h" strict-transport-security)" ]] && ok "HSTS is sent ($(hdr "$h" strict-transport-security))" || bad "no HSTS header"
grep -q "rel=\"canonical\" href=\"$SITE/\"" "$work/home.html" && ! grep -qi 'noindex' "$work/home.html" \
  && ok "canonical is $SITE/ and the page may be indexed" || bad "canonical or robots unexpected"
c="$(hdr "$(via_proxy -D - -o /dev/null "$ORIGIN/")" x-nova-cache)"
[[ "$c" == HIT ]] && ok "the page cache answers the second request (HIT)" || bad "second request not from the page cache ($c)"
h="$(curl -q -sS --max-time 20 -H "Host: $HOST" -D - -o /dev/null "$ORIGIN/" | tr -d '\r')"
[[ "$(code "$h")" == 301 && "$(hdr "$h" location)" == "$SITE/" && -z "$(hdr "$h" strict-transport-security)" ]] \
  && ok "plain HTTP is redirected to HTTPS, without HSTS" || bad "plain HTTP: $(sed -n 1p <<<"$h") location=$(hdr "$h" location)"
h="$(via_proxy -D - -o /dev/null "$ORIGIN/wp-admin/")"
[[ "$(hdr "$h" location)" == "$SITE/wp-login.php"* ]] && ok "wp-admin sends visitors to the HTTPS sign-in page" || bad "wp-admin: $(sed -n 1p <<<"$h") location=$(hdr "$h" location)"
h="$(via_proxy -D - -o /dev/null "$ORIGIN/wp-login.php")"
[[ "$(code "$h")" == 200 ]] && grep -qi '^set-cookie: wordpress_test_cookie=.*secure' <<<"$h" \
  && ok "sign-in page 200 and its cookie is marked Secure" || bad "sign-in page: $(sed -n 1p <<<"$h")"

step "only the proxy is believed"
peer="$(dc exec -T cron sh -c "command -v curl >/dev/null && curl -s -o /dev/null -w '%{http_code}' -H 'Host: $HOST' -H 'X-Forwarded-Proto: https' http://wordpress/" 2>/dev/null | tr -d '\r')"
[[ "$peer" == 301 ]] && ok "another container that claims HTTPS is redirected like plain HTTP (301)" || bad "another container that claims HTTPS got: ${peer:-no answer}"
last=''
for _ in 1 2 3 4 5 6; do last="$(CLIENT_IP=203.0.113.7 via_proxy -o /dev/null -w '%{http_code}' -d 'log=nobody&pwd=wrong&wp-submit=1' "$ORIGIN/wp-login.php")"; done
other="$(CLIENT_IP=203.0.113.8 via_proxy -o /dev/null -w '%{http_code}' "$ORIGIN/wp-login.php")"
[[ "$last" == 429 && "$other" == 200 ]] && ok "sign-in lockout follows the visitor address the proxy reports (6th failure 429, another visitor 200)" \
  || bad "lockout by forwarded address: 6th failure $last, another visitor $other"

step "backup, test-restored"
bash scripts/backup.sh now production-smoke >"$work/backup.log" 2>&1 && grep -q 'verified=true' "$work/backup.log" \
  && ok "backup taken and test-restored ($(grep -o 'database [^)]*' "$work/backup.log" | tail -n 1))" || { bad "backup failed"; tail -n 5 "$work/backup.log"; }

step "logs"
n="$(dc logs wordpress 2>&1 | grep -ci 'PHP \(Fatal\|Warning\|Deprecated\|Parse\)')"
if [[ "$n" == 0 ]]; then ok "no PHP errors in the web log"; else
  bad "$n PHP error lines in the web log"
  dc logs wordpress 2>&1 | grep -i 'PHP \(Fatal\|Warning\|Deprecated\|Parse\)' | cut -c1-300 | sort | uniq -c | sort -rn | head -n 5
fi

printf '\nResult: %d passed, %d failed\n' "$PASS" "$FAIL"
[[ "$FAIL" == 0 ]] || exit 1
printf 'PASS: the production override works on this computer\n'
