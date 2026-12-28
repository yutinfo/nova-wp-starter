#!/usr/bin/env bash
# Dev check: an administrator without 2FA (enforcement "on") must not be able to use admin powers
# through wp-admin, REST, admin-ajax or admin-post. Creates and removes a temporary local test admin.
#   bash scripts/dev/test-2fa-enforcement.sh [base-url]     (or BASE=... in the environment)
set -u
BASE="${1:-${BASE:-http://localhost:8080}}"
JAR="${TMPDIR:-/tmp}/nova-2fa-test-cookies.txt"
PW="$(node -e "console.log(require('crypto').randomBytes(16).toString('hex'))")"
wpcli() { MSYS_NO_PATHCONV=1 docker compose run --rm -T wpcli "$@" 2>/dev/null | tr -d '\r'; }

wpcli wp user create nova2fatest nova2fatest@example.test --role=administrator --user_pass="$PW" --porcelain >/dev/null
wpcli wp eval '$o = get_option("nova_security", []); $o = is_array($o) ? $o : []; $o["twofa_mode"] = "on"; update_option("nova_security", $o);'

: > "$JAR"
curl -s -c "$JAR" -b "$JAR" -o /dev/null "$BASE/wp-login.php"
curl -s -c "$JAR" -b "$JAR" -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null \
  -w "login            : %{http_code} -> %{redirect_url}\n" \
  --data-urlencode "log=nova2fatest" --data-urlencode "pwd=$PW" -d "wp-submit=1&testcookie=1" "$BASE/wp-login.php"
curl -s -b "$JAR" -o /dev/null -w "wp-admin/users  : %{http_code} -> %{redirect_url}\n" "$BASE/wp-admin/users.php"
curl -s -b "$JAR" -o /dev/null -w "wp-admin/profile: %{http_code}\n" "$BASE/wp-admin/profile.php"
NONCE="$(curl -s -b "$JAR" "$BASE/wp-admin/admin-ajax.php?action=rest-nonce")"
echo "rest nonce       : ${#NONCE} chars"
curl -s -b "$JAR" -H "X-WP-Nonce: $NONCE" -o /dev/null -w "REST users edit  : %{http_code}\n" "$BASE/wp-json/wp/v2/users?context=edit"
curl -s -b "$JAR" -H "X-WP-Nonce: $NONCE" -o /dev/null -w "REST settings    : %{http_code}\n" "$BASE/wp-json/wp/v2/settings"
curl -s -b "$JAR" -H "X-WP-Nonce: $NONCE" -H 'Content-Type: application/json' -o /dev/null \
  -w "REST create admin: %{http_code}\n" \
  -d '{"username":"evil","email":"evil@example.test","password":"Xx123456789!xyz","roles":["administrator"]}' "$BASE/wp-json/wp/v2/users"
curl -s -b "$JAR" -H "X-WP-Nonce: $NONCE" -o /dev/null -w "REST own profile : %{http_code}\n" "$BASE/wp-json/wp/v2/users/me?context=edit"

if wpcli wp user get evil --field=ID | grep -q '[0-9]'; then echo "FAIL: privilege escalation created user 'evil'"; wpcli wp user delete evil --yes >/dev/null; else echo "PASS: no user created"; fi
wpcli wp user delete nova2fatest --yes >/dev/null
wpcli wp eval '$o = get_option("nova_security", []); $o = is_array($o) ? $o : []; $o["twofa_mode"] = "auto"; update_option("nova_security", $o);'
: > "$JAR"
echo "cleanup done (test user removed, mode back to auto)"
