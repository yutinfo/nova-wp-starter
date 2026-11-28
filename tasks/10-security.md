# Task 10 — Security: Hardening + LoginGuard + FormShield (agy A)

Read first: `docs/DECISIONS.md` (binding contracts + file ownership), `AGENTS.md`, `wp-content/plugins/nova-core/src/Plugin.php`, `src/Hardening.php` (current), `src/Support/Request.php`, `src/Csp.php` (already done — do not touch).
Your files only (under `wp-content/plugins/nova-core/`): `src/Hardening.php`, `src/LoginGuard.php`, `src/FormShield.php`, `assets/form-shield.js`. Three other agents edit other files in parallel; ignore their errors. Write files with your file tools. No PHP on host, no network.
Goal: close every realistic WordPress attack path for a company site without breaking the editor, Polylang, CF7, the page cache, or logged-in admin use. Apache already blocks a lot (see DECISIONS "Environment facts") — the plugin must still be safe on hosts without our Apache config.

## A. Hardening.php (extend; keep every feature behind `apply_filters( "nova_core_feature_{$name}", true )`)
Keep current features (xmlrpc off, generator, `?author=` block, REST users hidden, headers). Add:
1. **Usernames** (D8): `is_author()` → 404 (set_404 + status + nocache) for visitors; `oembed_response_data` → remove `author_name`, `author_url`; core users sitemap provider removed; `/wp/v2/users` hidden for visitors also via `?rest_route=`; block `author` query var for visitors in `request` filter (before canonical redirect).
2. **XML-RPC/pingbacks**: also remove `X-Pingback` header, `pingback.ping` / `pingback.extensions.getPingbacks` methods, `pings_open` false, disable self-pings.
3. **Comments off by default** (D11, feature `comments_off`): `comments_open`/`pings_open` false for all posts, `comments_array` → [] on front end, remove comment feed links, `rest_endpoints` remove `/wp/v2/comments` POST for visitors, hide "Comments" admin bar node. When the feature is disabled everything returns to normal.
4. **Application passwords off** (feature `app_passwords_off`), **registration off** (`pre_option_users_can_register` → 0, feature `registration_off`), `default_role` forced to `subscriber` if someone tries to change it to an elevated role via options (log `settings_saved` warning).
5. **Version leaks**: on the front end and login page, replace `ver=` values equal to the WordPress version in script/style URLs with a short HMAC of the version (keep cache-busting, hide version).
6. **Uploads**: for users without `manage_options`, `upload_mimes` limited to jpg|jpeg|png|gif|webp|avif|pdf (+ svg only if Safe SVG is active); deny double extensions like `file.php.jpg` in `wp_handle_upload_prefilter`.
7. **Security headers** stay as now for portability (Apache dedupes) + add `Cross-Origin-Opener-Policy: same-origin`, `X-Permitted-Cross-Domain-Policies: none`; extend Permissions-Policy to the same list Apache uses (see `docker/wordpress/nova.conf`). Do NOT send CSP (Csp owns it).
8. **Auto-updates** (D4): `auto_update_plugin` true, `auto_update_translation` true, `auto_update_theme` false, `allow_minor_auto_core_updates` true.
9. **Auth cookie lifetime**: 8 h normal, 7 days with "remember me" (`auth_cookie_expiration`).
10. **security.txt**: serve `/.well-known/security.txt` (text/plain, RFC 9116): Contact `mailto:` company email (`Settings::get('email')`), Expires = 1 year ahead (computed), Preferred-Languages: th, en, Canonical URL. Handle in `parse_request`/`init` early for that exact path only.
11. **Site Health** (`site_status_tests`, direct tests, label "Nova security"): warn if production and any of: `WP_DEBUG` true, `DISALLOW_FILE_EDIT` not true, `FORCE_SSL_ADMIN` not true, a user with login `admin` exists, no admin has 2FA (Two Factor plugin), XML-RPC reachable, `blog_public` = 0 in production, PHP < 8.3.
12. **Login page privacy**: generic error for every login failure (`login_errors` → "Login failed. Check your details and try again." and Thai when the site language is Thai), lost-password never reveals whether an account exists (always show the same success notice; `lostpassword_errors` filter), remove the "← Go to site" username hints if any.

## B. LoginGuard.php (D9, D10)
- Count failures on `wp_login_failed( $username, $error )` per **IP** (`Request::ip_hash()`), window 15 min: 5 failures → lock that IP 15 min; 3 lockouts within 24 h → lock 24 h. Account-wide: ≥ 20 failures for one username across IPs within 1 h → email the admin once per hour + log `login_attack_account`; **never lock the account for other IPs**.
- Enforce on `authenticate` (priority 1): locked IP → `WP_Error( 'nova_locked', generic message incl. minutes left )`, HTTP 429 with `Retry-After` on wp-login.php. Also on `lostpassword_post` / password reset: 3 requests / 15 min per IP.
- Success (`wp_login`) clears the IP counter; log `login_success` (user ID + role, no password, no IP — use ip_hash).
- Allowlist IPs/CIDRs setting (never locked). Admin page **Settings → Nova Security** (`nova-security`): thresholds, allowlist, 2FA enforcement mode (`auto` = production only (default) | `on` | `off`), roles that require 2FA (default administrator, editor), table of active lockouts (hash, until, count) with Unlock buttons (nonce + `manage_options`), and the last 20 CSP reports from `\Nova\Core\Csp::recent_reports()` (read-only).
- **2FA enforcement**: if `class_exists( 'Two_Factor_Core' )` and enforcement active and the user has a required role and `! Two_Factor_Core::is_user_using_two_factor( $user_id )`: in `admin_init`/`current_screen`, allow only `profile.php`, `admin-ajax.php`, `admin-post.php`, logout; redirect everything else to `profile.php#two-factor-options` with a persistent admin notice explaining why (EN + TH). Front-end admin bar still works. Log `twofa_enforced` once per session. WP-CLI and cron unaffected.
- Storage: transients (Redis). Keys `nova_lg_*`. Clean, typed code.

## C. FormShield.php + assets/form-shield.js (Contact Form 7 anti-spam, no third-party captcha)
Remember: the contact page is page-cached and shared by all visitors (DECISIONS) → no per-visitor or time-stamped values rendered server-side.
- `wpcf7_form_elements`: append a visually hidden honeypot field (`<span class="nova-hp" aria-hidden="true"><label>Website<input type="text" name="nova_hp_url" tabindex="-1" autocomplete="off"></label></span>`, hidden with an inline style is fine — no inline JS) and an empty hidden input `nova_ts`.
- `assets/form-shield.js` (enqueue on the same pages CF7 JS loads — hook `wpcf7_enqueue_scripts`): on first `focusin`/`input` inside a `.wpcf7-form`, write `Date.now()` into `nova_ts`. Tiny, defer, no globals.
- `wpcf7_spam` filter → spam (return true) if: honeypot not empty; `nova_ts` missing/invalid; elapsed < 3 s or > 6 h; message contains > 3 URLs; any field > 5000 chars; same IP > 5 submissions / 10 min (transient). Log `form_spam_blocked` with the reason (no message content). Also add `wpcf7_skip_spam_check` never forced.
- Must keep normal submissions working (lead will test a real submit on the cached contact page and in Mailpit).

## Deliver
Files changed, every feature name (for `nova_core_feature_*`), exact WP hooks used, anything you were unsure about (list function names so the lead verifies them), what you could not verify. Do not commit.
