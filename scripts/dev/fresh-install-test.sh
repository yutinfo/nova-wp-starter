#!/usr/bin/env bash
# Installs Nova from nothing in a second, isolated copy of the stack and runs the black-box checks
# against it. The everyday stack only ever re-runs scripts/setup.sh on a site that is already
# installed; this is the test for a new one (it caught setup.sh silently skipping every plugin
# after the first one under WP-CLI 3).
#
#   bash scripts/dev/fresh-install-test.sh            install, seed, back up, check, remove
#   KEEP=1 bash scripts/dev/fresh-install-test.sh     leave the copy running at the printed URL
#   docker compose -p novafresh down -v               remove a copy that was kept
#
# The copy has its own containers, volumes and network (compose project "novafresh") and its own
# ports; the normal stack is not touched. It reuses the database and administrator test values
# from .env. Takes about 5 minutes. Exit code 0 = everything passed.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 2

PROJECT="${FRESH_PROJECT:-novafresh}"
MAIN="$(sed -n 's/^name:[[:space:]]*//p' docker-compose.yml | head -n 1)"
FOLDER="$(basename "$PWD" | tr '[:upper:]' '[:lower:]')"
# Everything below ends in "down -v" on this project: it must never be the real one.
if [[ ! "$PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ || "$PROJECT" == "$MAIN" || "$PROJECT" == "$FOLDER" ]]; then
  echo "FRESH_PROJECT must name a throwaway compose project, not \"${MAIN:-$FOLDER}\"." >&2
  exit 2
fi

export COMPOSE_PROJECT_NAME="$PROJECT" COMPOSE_PROGRESS=quiet
export WP_PORT="${FRESH_PORT:-8094}" MAIL_UI_PORT="${FRESH_MAIL_PORT:-8026}" PMA_PORT="${FRESH_PMA_PORT:-8096}"
URL="http://localhost:$WP_PORT"
work="$(mktemp -d)" || exit 2
BACKUP_DIR="$(cd "$work" && { pwd -W 2>/dev/null || pwd; })" # Windows form under Git Bash, for Docker
export BACKUP_DIR

dc() { MSYS_NO_PATHCONV=1 docker compose "$@"; }
# The wpcli service takes WP_URL from the .env file, not from this shell: without -e the copy would
# be installed with the URL of the normal stack and every page would redirect there.
wpcli() { dc run --rm -T -e WP_URL="$URL" wpcli "$@"; }
step() { printf '\n\033[1m==> %s\033[0m\n' "$1"; }

cleanup() {
  if [[ "${KEEP:-0}" == 1 ]]; then
    printf '\nKept: %s  (remove with: docker compose -p %s down -v; backups in %s)\n' "$URL" "$PROJECT" "$BACKUP_DIR"
    return
  fi
  dc down -v --remove-orphans >/dev/null 2>&1
  rm -rf -- "$work" 2>/dev/null || echo "note: could not remove $work"
}
trap cleanup EXIT

step "empty stack: project $PROJECT at $URL"
dc down -v --remove-orphans >/dev/null 2>&1
# No --wait: the backup container only turns healthy after its first backup, minutes after setup.
# "up -d" still returns only when the database, Redis and WordPress are healthy (cron depends on them).
dc up -d || { echo "FAIL: the stack did not start (is port $WP_PORT or $MAIL_UI_PORT in use?)"; exit 1; }

step "scripts/setup.sh on a new site"
wpcli sh /scripts/setup.sh || { echo "FAIL: setup.sh"; exit 1; }

step "demo content"
wpcli wp eval-file /scripts/seed-content.php || { echo "FAIL: seed-content.php"; exit 1; }

failed=''
step "first backup, test-restored"
bash scripts/backup.sh now fresh-install || failed="$failed backup"

step "page cache checks"
bash scripts/dev/test-page-cache.sh "$URL" || failed="$failed page-cache"

step "security checks"
bash scripts/security-check.sh "$URL" || failed="$failed security"

if [[ -n "$failed" ]]; then
  printf '\nFAIL:%s\n' "$failed"
  exit 1
fi
printf '\nPASS: new installation works (setup, seed, backup, page cache, security checks)\n'
