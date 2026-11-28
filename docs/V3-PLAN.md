# Nova v3 — draft plan (for critique before we build)

Owner: Claude (lead). Reviewers: Codex, agy. After review the decisions go to `docs/DECISIONS.md`.
Goals from the client (verbatim intent): (1) performance and PageSpeed as high as a hand-built Next.js site, (2) build our own replacements for freemium plugins, or anything better/cheaper, (3) security as high as possible, close vulnerabilities and future attack opportunities. Everything free. Must stay an editable WordPress block site (TH/EN, Polylang).

## Baseline measured today (local Docker, Lighthouse 12.8 mobile, light scheme)
- Home: Perf 84–86, LCP 3.9–4.0 s (TTFB 456 ms, load delay 1.0 s, **render delay 2.5 s**), CLS 0–0.08, TBT 20 ms, A11y 100, BP 100. Desktop Perf 97.
- Home HTML 142 KB raw / 25 KB gzip, 28 inline `<style>` blocks, 5 stylesheets: core navigation, Polylang switcher, CF7, Complianz cookieblocker, theme style.css (≈36 KB).
- Scripts on every page: CF7 (swv + index + wp-hooks + wp-i18n), Polylang switcher JS + cookie script, Complianz inline, emoji detection, Yoast JSON-LD, theme modules (theme/effects/counter), core navigation view module + Interactivity runtime, speculation rules.
- Server: Apache 2.4 (deflate, expires, rewrite on; brotli/headers available, off), PHP 8.4, OPcache on (JIT off), GD + Imagick both support AVIF + WebP. Redis object cache on. No page cache active (WP Super Cache installed, off).
- Security today: XML-RPC off (filter only), generator removed, `?author=N` blocked, `/wp/v2/users` hidden for guests, 4 basic headers, DISALLOW_FILE_EDIT, Limit Login Attempts plugin, Two Factor plugin (not enforced), Wordfence installed/off.

## A. Performance plan
1. **Own full-page cache `PageCache`** (replaces WP Super Cache): `advanced-cache.php` drop-in serves HTML from Redis before WordPress loads (target TTFB < 30 ms). Key = scheme+host+path (+ allow-listed query: none; utm_* stripped). Bypass: non-GET/HEAD, logged-in/`wp-*`/`comment_author_*`/`woocommerce_*` cookies, `wp-admin`, `wp-login`, REST, feeds?, search, 404s (short TTL), previews, password posts, pages with `DONOTCACHEPAGE`. Store status, safe headers, body (gzip-compressed in Redis). Purge: everything on content change (post save/delete/trash, term change, menu/nav, options in allow-list, theme/customizer, Polylang string/translation save, plugin (de)activation) — whole-site purge via versioned key prefix (O(1)). TTL 24 h. Preload after purge: home + nav links per language (cron, small). `X-Nova-Cache: HIT|MISS|BYPASS` header. Admin bar "Purge cache" button.
2. **CSP nonce compatible with cache**: cached body/headers store a placeholder; on every HIT the drop-in generates a fresh nonce and substitutes it (body + CSP header). See C.2.
3. **Asset diet** (`Performance` module): load CF7 CSS/JS only on pages that contain a CF7 form; dequeue Polylang switcher JS/CSS (we render our own TH/EN styles); remove emoji detection, wp-embed, oEmbed discovery, RSD/WLW/shortlink, REST `<link>` in head, jQuery on front end unless a plugin truly needs it; remove global-styles bits not used? (careful). Disable Complianz/Yoast/EWWW/Simple History/Limit Login/WP Super Cache after replacements exist.
4. **CSS**: inline the theme stylesheet (raise `styles_inline_size_limit`, `wp_style_add_data(..,'path')`) so there is no render-blocking CSS request; keep block CSS on-demand (`should_load_separate_core_block_assets`). Consider critical-CSS split only if inline > 50 KB.
5. **LCP**: hero image as AVIF/WebP, correct `sizes`, `fetchpriority=high`, emit `<link rel=preload as=image imagesrcset imagesizes>` for the first hero image; hero never starts at opacity 0 (done).
6. **Fonts**: preload the 2 critical WOFF2 (Sora variable, Plex Thai 400 Thai subset); `font-display: swap` + metric-compatible fallback (`size-adjust`, `ascent-override`) to keep CLS ~0.
7. **Images (`Images` module, replaces EWWW)**: uploads produce AVIF (fallback WebP) sub-sizes via `image_editor_output_format`; quality 60 AVIF / 78 WebP; strip metadata; regenerate existing media once (WP-CLI). Keep originals.
8. **Navigation feel**: speculation rules → `prerender` with `moderate` eagerness (core filter) + existing cross-document View Transitions → near-instant page changes like a Next.js app router.
9. **HTTP**: enable brotli + headers; long-lived `Cache-Control: public, max-age=31536000, immutable` for versioned static assets (`?ver=`), fonts, uploads; HTML `no-cache` for browsers (page cache is server-side). ETags off for static behind versioning.
10. **PHP**: OPcache tuned (memory 192 MB, interned strings, `validate_timestamps=0` in production), realpath cache.

## B. Own plugins (nova-core modules) — from ROADMAP + new
| module | replaces | notes |
|---|---|---|
| PageCache | WP Super Cache | A.1 |
| Performance | — | A.3–A.6, A.8 |
| Images | EWWW | A.7 |
| Seo | Yoast SEO | meta title/description/canonical/robots, OG/Twitter, JSON-LD (Organization, WebSite, BreadcrumbList, BlogPosting, Service, CreativeWork), sitemap tweaks (core), editor sidebar panel in plain JS (no build) |
| LoginGuard | Limit Login Attempts | lockouts in Redis/transients, generic errors, admin unlock page, enforce Two Factor for administrators in production |
| FormShield | (new) | CF7 spam: honeypot + min fill time + per-IP rate limit + link limit (via `wpcf7_spam`) |
| Consent | Complianz | PDPA cookie banner (`<dialog>`), Google Consent Mode v2 defaults, script activation by category, consent log table |
| ActivityLog | Simple History | custom table, key events, CSV export, retention 180 d |
| Security | (extends Hardening) | C below |

Keep (free, good): Polylang, Contact Form 7, Flamingo, Redis Object Cache, Redirection, Two Factor, UpdraftPlus, Safe SVG, Icon Block, Create Block Theme, Duplicate Post, Query Monitor (local only), FluentSMTP/Site Kit/Wordfence (installed, off).

## C. Security plan
1. **Headers** (all responses via Apache, HTML via PHP): HSTS (only over HTTPS, 1 y + includeSubDomains, preload-ready), X-Content-Type-Options, Referrer-Policy strict-origin-when-cross-origin, Permissions-Policy (deny camera/mic/geo/payment/usb/serial/bluetooth/interest-cohort…), X-Frame-Options SAMEORIGIN + `frame-ancestors 'self'`, Cross-Origin-Opener-Policy same-origin, Cross-Origin-Resource-Policy same-site.
2. **CSP (front end, enforced)**: `default-src 'self'; script-src 'nonce-{N}' 'strict-dynamic'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; frame-src 'self' https://www.google.com https://www.youtube-nocookie.com; frame-ancestors 'self'; form-action 'self'; base-uri 'self'; object-src 'none'; upgrade-insecure-requests` (+ `report-to` endpoint, rate-limited, logged to ActivityLog). Nonce added through `wp_script_attributes` / `wp_inline_script_attributes` (covers enqueued scripts, script modules, import map, speculation rules). Admin area: no strict CSP (third-party admin UIs), only frame-ancestors.
3. **WordPress**: XML-RPC blocked at Apache too; application passwords off; author archives + user sitemap off (no username leaks); REST users hidden (done) + `/wp/v2/users` and `?rest_route=` variants; comments closed by default (company site) and pingbacks off; uploads limited to images/PDF/SVG(Safe SVG) for non-admins; `DISALLOW_FILE_MODS` + `FORCE_SSL_ADMIN` in production; core auto-updates for minor + security; login page: no hints, LoginGuard, 2FA enforced for admins in production; security.txt.
4. **Apache**: ServerTokens Prod, ServerSignature Off, TraceEnable Off, Options -Indexes, deny `wp-config.php`, `readme.html`, `license.txt`, `wp-admin/install.php`, `xmlrpc.php`, dotfiles (`.env`, `.git`, `.ht*`), backups/logs (`*.sql|*.log|*.bak|*.zip` in web root), `debug.log`; no PHP execution in `wp-content/uploads`.
5. **PHP**: `expose_php Off`, `allow_url_fopen` keep (needed for updates?) / `allow_url_include Off`, `disable_functions` exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec (web container only — WP-CLI container unaffected), secure session cookie flags.
6. **Docker**: DB/Redis not published (already), Redis password, `no-new-privileges`, reduced capabilities, production override file without Mailpit/phpMyAdmin, custom code mounted read-only in production, health checks.
7. **Process**: activity log, backups (UpdraftPlus remote), dependency updates via WP-CLI cron, a security test script (`scripts/security-check.sh`) that we run after each change.

## D. Team split (proposal)
- Codex (Sol high): PageCache + Performance + Images (all performance-critical, one owner).
- Codex (Sol medium, parallel): Seo module.
- agy run A (Neon high): Security (CSP/headers/WordPress hardening) + LoginGuard + FormShield.
- agy run B (Neon medium/high, parallel): Consent + ActivityLog.
- Claude: shared contracts (`Plugin.php` registry, `Csp` class), Dockerfile/Apache/PHP config, setup.sh, integration, Lighthouse loop, security test script, final QA.

## Questions for reviewers
1. Is an own Redis page cache with nonce substitution the right call vs. keeping WP Super Cache / using Apache-level caching? Risks we are missing (cache poisoning, Vary, language, CF7 nonces, REST nonces in markup, Polylang cookie, consent state)?
2. Will `script-src 'nonce' 'strict-dynamic'` break anything in WP 7.1 core front end (import maps, Interactivity API, speculation rules, block view modules, admin bar for logged-in users, CF7, Polylang)? Better alternative?
3. What else would you change to reach Lighthouse mobile ≥ 95 consistently (LCP < 1.8 s)?
4. Security: what important control is missing, or which item is risky / likely to break the site?
5. Anything in the team split you would change (ownership, file conflicts, order)?
Answer in your message (do not write files). Be concrete and short: numbered findings, each with "why" and "recommendation".
