# Task 13 — Fixes from the Codex security audit: Consent / ActivityLog (agy B)

Your files only: `wp-content/plugins/nova-core/src/Consent.php`, `src/ActivityLog.php`, `src/ActivityLog/**`, `assets/consent.js`, `assets/consent.css`. Others edit other files in parallel.
Read `docs/DECISIONS.md`. New shared helper (use it): `Nova\Core\Support\RateLimiter` — `hit( string $key, int $window ): int` atomic counter, `once( string $key, int $ttl ): bool`.
No PHP on host; write carefully. Keep everything cache-safe (identical HTML for all visitors) and CSP-safe (inline script text identical for all visitors).

## 1. MEDIUM — consent must match the current policy and enabled categories (Consent.php ~256, consent.js ~259)
- The static Consent Mode head script must only grant from the cookie if `cookie.v === <current policy version>`; treat analytics/marketing as granted only if that category is enabled in settings. The current version and enabled categories are site-wide values (same for all visitors), so they may be printed into the static script text.
- consent.js loader: never activate a `data-nova-consent` category that is disabled in settings, and never act on a cookie whose `v` differs from the current version (show the banner again instead).

## 2. MEDIUM — consent evidence must not be forgeable (Consent.php ~429, ~493)
- `POST /nova/v1/consent`: reject unless `Origin` (or `Referer` when Origin is absent) host equals the site host; reject `version` ≠ current policy version; reject categories that are disabled (store them as false).
- Server-issued receipt: the server generates the consent ID (`wp_generate_uuid4()`) when the request has none, and returns `{ id, sig }` where `sig = hash_hmac( 'sha256', id, wp_salt( 'auth' ) )`. The browser stores `id` + `sig` in the `nova_consent` cookie. Later updates for an existing ID are accepted only with a valid `sig` (`hash_equals`). Unknown ID without sig → treat as new (new server ID).
- Rate limit with `RateLimiter::hit( 'consent:' . Request::ip_hash(), HOUR_IN_SECONDS ) > 10` → 429.
- Remember the response must not be cached by the page cache (REST is never cached — fine).

## 3. MEDIUM — anonymous traffic must not silence the audit log (ActivityLog.php ~30, ~177)
- Two daily quotas: **public** events (no logged-in user: e.g. login_failed, login_blocked, password_reset_limited, form_spam_blocked, csp_violation) cap 1,500/day; **privileged** events (a logged-in user, or role/plugin/option/content changes) are never dropped (soft cap 50,000/day only as a safety valve).
- Add `login_blocked` and `password_reset_limited` to the aggregated event list (one row per key per hour + count) like `login_failed`.
- Use `RateLimiter` for the daily counters (atomic).

## Deliver
Changed functions, the new cookie format, anything unsure. `node --check assets/consent.js`. Do not commit.
