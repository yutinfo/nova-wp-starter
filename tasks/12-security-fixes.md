# Task 12 — Fixes from the Codex security audit: LoginGuard / Hardening / FormShield (agy A)

Your files only: `wp-content/plugins/nova-core/src/{LoginGuard,Hardening,FormShield}.php`, `assets/form-shield.js`. Others edit other files in parallel.
Read `docs/DECISIONS.md`. New shared helper (already written, use it): `Nova\Core\Support\RateLimiter` — `hit( string $key, int $window ): int` (atomic Redis INCR, returns new count), `count()`, `reset()`, `once( string $key, int $ttl ): bool` (true only for the first caller in the window).
No PHP on host; write carefully; the lead lints and tests in Docker.

## 1. HIGH — 2FA enforcement must cover every entry point (LoginGuard.php ~274, ~946)
Today an administrator without 2FA (in enforcement mode) is only redirected on admin screens; REST, admin-ajax and admin-post still run with full capabilities (e.g. create another admin through the REST API with a nonce from admin-ajax).
Fix at the capability layer: `add_filter( 'user_has_cap', …, PHP_INT_MAX, 4 )`: if enforcement applies to that user (required role, Two Factor active, not enrolled, not `WP_CLI`), return only `[ 'read' => true, 'level_0' => true ]` (+ keep `exist`). Editing one's own profile only needs `read` in core's `map_meta_cap`, so enrollment on profile.php keeps working (Two Factor's own REST/AJAX for TOTP setup checks `edit_user` on self → `read`). Keep the existing redirect + notice for UX. Make sure the filter cannot recurse (do not call `current_user_can`/`user_can` inside it; read roles from `$user->roles`). If Two Factor is inactive while enforcement is `on`/production: do not lock anyone out, but show a persistent admin notice + Site Health critical result ("2FA cannot be enforced: Two Factor plugin inactive").

## 2. MEDIUM — atomic rate limits (LoginGuard ~228, ~821; FormShield ~216)
Replace transient read-then-write counters with `RateLimiter::hit()`: login failures per IP (window 15 min), lockout escalation counter (24 h), per-username attack counter (1 h), lost-password per IP (15 min), CF7 submissions per IP (10 min). Lock decision = `hit() > threshold`. Admin alert e-mail "at most once per hour" → `RateLimiter::once()`. Keep the lockout list shown on Settings → Nova Security working (store lockout records as now, but decisions come from the atomic counters).

## 3. MEDIUM — do not flood the activity log from anonymous traffic (LoginGuard ~239)
Each rejected password-reset / locked login currently emits its own `nova_core_log` event. Emit `password_reset_limited` and `login_blocked` at most once per IP hash per 15 min via `RateLimiter::once()`; include the running count in the context.

## 4. LOW — account enumeration on login + reset (Hardening ~682, ~702, ~741)
- Add an `authenticate` filter at priority 99 (after core and LoginGuard): if the result is a `WP_Error` with code `invalid_username`, `invalid_email`, `incorrect_password` (or `empty_*`), return `new WP_Error( 'nova_invalid_credentials', <generic message> )`. That also stops wp-login.php re-filling the username only for valid accounts. Keep `nova_locked` untouched.
- Lost password: always redirect to the same `wp-login.php?checkemail=confirm` for both outcomes, and ignore any caller-supplied `redirect_to` on the lost-password/reset flow (use `lostpassword_redirect` / `login_redirect` only with `wp_validate_redirect` to `admin_url()`/home).

## Deliver
Changed functions, how you verified recursion safety in `user_has_cap`, anything unsure. `node --check` JS if touched. Do not commit.
