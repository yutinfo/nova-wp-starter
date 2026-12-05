# Nova v3 — decisions & contracts

Decided by Claude (lead) after reviews by Codex (gpt-6.2-sol) and agy (gemini-4-argon) of `docs/V3-PLAN.md`, 2026-11-28.
**This file supersedes DESIGN.md / VISUAL.md where they conflict** (current truth: fonts `sora` + `plex-thai`, palette slug `outline` not `border`, plugin list below).

## Decisions
| # | Decision | Why (reviewer input) |
|---|---|---|
| D1 | **Own Redis page cache** (`PageCache` + `advanced-cache.php` drop-in), replaces WP Super Cache | Full control of eligibility, host validation, generation-safe purge, stores CSP header with the page; one plugin fewer. Acceptance list = both reviewers' risk lists (see PageCache contract). |
| D2 | **Hash-based CSP, no nonces** (`script-src 'self' 'sha256-…'`) | A hash is identical on every cache hit → no per-request rewriting, no placeholder an attacker could reflect (agy #3), works with any cache (Codex #1). REST JSONP disabled so `'self'` is not a JSONP gadget. Enforced for visitors, Report-Only for logged-in users, switch `NOVA_CSP_MODE`. Implemented by Claude in `src/Csp.php`. |
| D3 | Fix LCP render delay first: Sora gets a Latin `unicode-range`, language-aware font preloads, correct hero `sizes`, hero not animated on mobile, CSS minified + inlined, CF7/Polylang/emoji assets removed where unused | Codex #3, agy #6–7 |
| D4 | **No `DISALLOW_FILE_MODS`**; keep `DISALLOW_FILE_EDIT`; core minor + plugin + translation auto-updates on; theme auto-update off; `opcache.revalidate_freq=60` in production instead of `validate_timestamps=0` | Codex #4, agy #8 — security updates must keep flowing |
| D5 | Client IP = `REMOTE_ADDR` only; `NOVA_TRUSTED_PROXIES` opt-in for reverse proxies | agy #9 |
| D6 | Redis: password, `maxmemory 256mb allkeys-lru`, object cache DB 0 (`WP_REDIS_MAXTTL` 1 day), page cache DB 1 | agy #9 |
| D7 | CSP reports → capped list in object cache + deduped log event, never raw DB inserts | agy #9 |
| D8 | Username leaks closed: `?author=` 403 at Apache, author archives 404, oEmbed author stripped, users sitemap off, REST users hidden, JSON-LD author = Organization | agy #9 |
| D9 | LoginGuard locks **IPs**, never a whole account (account-wide failures only alert) | Codex #4 |
| D10 | 2FA (Two Factor plugin) **enforced for administrators in production** after login: profile-only until enrolled; backup codes = recovery; WP-CLI recovery documented | Codex #4 |
| D11 | Comments + pingbacks closed site-wide by default (company site), switchable | attack/spam surface |
| D12 | Polylang: browser-language redirect off, `PLL_COOKIE` false — language comes from the URL only (cache-safe, no pre-consent cookie) | agy #4 |
| D13 | Images: uploads produce **WebP** sub-sizes (quality 78, metadata stripped); originals kept | broadest browser support, fast encode |
| D14 | Replace plugins only after their replacement passes checks; then remove from `setup.sh`: WP Super Cache, EWWW, Limit Login Attempts, Complianz, Yoast SEO, Simple History | Codex #5 |
| D15 | Claude owns `Plugin.php`, `Csp.php`, `Support/`, drop-in installation, Docker/Apache/PHP, `setup.sh`, integration tests | Codex #5, agy #10 |
| D16 | **Backups run in their own container** (`docker/backup`, MariaDB 11.4 image), replaces UpdraftPlus. Nightly `mariadb-dump --single-transaction` + `wp-content` tar, **every backup test-restored** into a throwaway MariaDB before it counts (`BACKUP_VERIFY=0` turns this off and Site Health then flags it), one lock on the shared work volume for every container, GFS retention 7/4/6, optional age encryption (public key on the server only) and rclone off-site copy that never deletes remote files by default. WordPress only reads a status file (read-only mount) → Nova → Backups, Site Health, e-mail alert; it cannot start, delete or restore backups. Restores go through `scripts/backup.sh`: confirm → stop web → pre-restore snapshot → unpack/check files → replace DB → files → flush caches → start web; a failure before the DB is touched changes nothing, a later one puts the snapshot back automatically (Codex review, tasks/17) | UpdraftPlus runs inside PHP (timeouts, writes into the read-only production code mount, Premium for incremental/multiple destinations); a backup is only real once it has been restored |

## File ownership (parallel work — touch nothing else)
| owner | files |
|---|---|
| Claude | `src/Plugin.php`, `src/Csp.php`, `src/Support/**`, `uninstall.php`, `nova-core.php`, `docker/**`, `docker-compose*.yml`, `scripts/**`, `docs/**` |
| Codex A (task 08) | `src/PageCache.php`, `src/PageCache/**`, `dropins/advanced-cache.php`, `src/Performance.php`, `src/Images.php`, **all theme files** `wp-content/themes/nova/**` |
| Codex B (task 09) | `src/Seo.php`, `src/Seo/**`, `assets/seo-panel.js` |
| agy A (task 10) | `src/Hardening.php`, `src/LoginGuard.php`, `src/FormShield.php`, `assets/form-shield.js` |
| agy B (task 11) | `src/Consent.php`, `src/ActivityLog.php`, `src/ActivityLog/**`, `assets/consent.js`, `assets/consent.css` |
Nobody edits `languages/*.po` in this round (lead regenerates later).

## Contracts
**Modules.** `final class Nova\Core\<Name>` in `src/<Name>.php`, constructor without arguments, `public function register(): void` that only adds hooks. `Plugin::MODULES` already lists: PageCache, Performance, Images, Seo, LoginGuard, FormShield, Consent, ActivityLog (skipped until the file exists). Each module can be disabled via `nova_core_module_<slug>`.
**Logging.** Emit `do_action( 'nova_core_log', string $event, array $context = [], string $level = 'info' )`. Never call ActivityLog directly. Event names snake_case: `login_failed`, `login_lockout`, `login_success`, `twofa_enforced`, `form_spam_blocked`, `csp_violation`, `cache_purged`, `settings_saved`, … Context must not contain passwords, raw IPs, or full emails of visitors.
**Client IP.** `Nova\Core\Support\Request::ip()` and `Request::ip_hash()` (HMAC, use for keys/logs).
**Rate limits / counters.** Transients (Redis-backed via object cache). Keys prefixed `nova_`.
**CSP.** `Csp` sends the header from an output buffer started at `template_redirect` (priority `PHP_INT_MIN`). Inline scripts are fine **only if their content is identical for every visitor of that URL** (they get hashed). Per-visitor data must come from cookies/JS at runtime, never from inline script text. No inline event handlers (`onclick=`) — `script-src-attr 'none'`. Third-party sources only via filter `nova_csp_directives`. External scripts must be same-origin files.
**Page cache eligibility (also affects every module).** Anything printed in HTML for anonymous visitors is shared by all visitors for up to 10 h. So: no per-visitor values, no WP nonces, no "logged in as" bits in anonymous HTML. If a page truly must not be cached, `define( 'DONOTCACHEPAGE', true )` or `do_action( 'nova_page_cache_bypass' )`. To purge after your data changes: `do_action( 'nova_page_cache_purge' )`.
**Settings pages.** Each module adds its own page under **Settings** with slug `nova-<module>` (e.g. `nova-security`, `nova-privacy`, `nova-seo`, `nova-performance`), Settings API, `manage_options`, nonces. Existing company settings stay at `nova-settings`.
**Front-end text.** Bilingual without .po: arrays keyed `th` / `en` selected by `function_exists('pll_current_language') ? pll_current_language('slug') : 'th'`, editable in the module's settings where useful. Natural Thai. Admin UI strings: English through `__( '…', 'nova-core' )`.
**Assets.** Plugin assets live in `wp-content/plugins/nova-core/assets/`, versioned with `filemtime()`, enqueued only where needed, no jQuery, no CDNs. JS: ES2020+, `defer` or `type=module`, guard every DOM query, no globals except one namespaced object if needed.
**PHP.** `declare(strict_types=1);`, typed signatures, escape on output, sanitize on input, capability + nonce on every admin action, `$wpdb->prepare` for every query with input, no `@`, no `extract`, no `eval`, no `unserialize` of input.
**WP-CLI.** Commands under `wp nova <group> <command>`, registered only `if ( defined( 'WP_CLI' ) && WP_CLI )`.

## Environment facts (verified 2026-11-28)
WordPress 7.1.5, PHP 8.4 (phpredis 6.2 installed in web + CLI images), Apache 2.4 with brotli/deflate/headers/expires, MariaDB 11.4, Redis 7 (password in `WP_REDIS_PASSWORD`, constants `WP_REDIS_HOST`). `WP_CACHE` is true. GD + Imagick support AVIF/WebP. Web PHP has `disable_functions` = exec, passthru, shell_exec, system, proc_open, popen, … (never use them). Apache already sends: X-Content-Type-Options, Referrer-Policy, X-Frame-Options, Permissions-Policy, COOP, HSTS (HTTPS only), CORP; blocks readme/license/xmlrpc/wp-config/dotfiles/backups, PHP in uploads, direct PHP in wp-includes/themes/nova-core, `?author=`.
