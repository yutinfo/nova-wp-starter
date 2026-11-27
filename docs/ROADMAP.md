# Roadmap — replace freemium plugins with our own (nova-core modules)

Goal: fewer plugins, no upsell banners, lighter site. Each item becomes a module in `wp-content/plugins/nova-core/src/`, behind a feature filter `nova_core_feature_<name>` like the hardening features, with its own settings section under **Settings → Nova**.
Status: **done** (2026-11-28) — all five built as nova-core modules (Images, LoginGuard, Consent, Seo, ActivityLog) plus PageCache, Performance, FormShield and Csp; replaced plugins removed by `scripts/setup.sh`. See `docs/DECISIONS.md` for what changed versus this plan (e.g. WebP instead of AVIF, hash-based CSP).

| # | Replaces | Module | Size | Order |
|---|---|---|---|---|
| 1 | EWWW Image Optimizer | `Images` | ~30 lines | round 1 |
| 2 | Limit Login Attempts Reloaded | `LoginGuard` | ~200 lines | round 1 |
| 3 | Complianz | `Consent` | ~400 lines + small JS | round 1 |
| 4 | Yoast SEO | `Seo` | ~500 lines | round 2 (before go-live) |
| 5 | Simple History | `ActivityLog` | ~300 lines + 1 table | round 2 |

Keep (do not rebuild): Polylang, UpdraftPlus, Safe SVG, Wordfence (or Cloudflare free WAF instead), plus all fully-free plugins.

## 1. Images (replaces EWWW)
- `image_editor_output_format`: JPEG/PNG uploads → WebP (AVIF when `wp_image_editor_supports(['mime_type'=>'image/avif'])`). Keep originals.
- `wp_editor_set_quality`: 78 for WebP/AVIF, 82 JPEG. Strip EXIF/GPS (Imagick `stripImage`) for privacy.
- `big_image_size_threshold` 2560. Setting: on/off, format (webp/avif), quality.
- Accept: upload a JPEG → generated sizes are .webp; front-end `<img>` uses them; no EWWW.

## 2. LoginGuard (replaces Limit Login Attempts)
- Count failures per IP (and per username) on `wp_login_failed`; store in object cache/transients (Redis in Docker).
- Lockout: 5 fails → 15 min; 3 lockouts in 24 h → 24 h. Generic error message (no "user exists" hint).
- Respect `REMOTE_ADDR` only (trusted proxy header configurable for Cloudflare).
- Also guards XML-RPC (already off) and the REST `/wp/v2/users` (already hidden).
- Email admin on long lockout; admin page lists active lockouts with "unlock" (nonce + `manage_options`).
- Works together with Two Factor (keep that plugin).
- Accept: 5 bad logins from one IP → blocked with 429/403 message; unlock works; good login after expiry works.

## 3. Consent (replaces Complianz)
- Bilingual banner (TH/EN via Polylang strings): Accept all / Reject / Preferences (necessary, analytics, marketing).
- Store choice in a first-party cookie `nova_consent` (JSON, 6 months) + optional consent log table (timestamp, hashed IP, choice, policy version) for PDPA evidence.
- Google Consent Mode v2 defaults (`denied`) printed early in `<head>`; update on choice. Scripts tagged `type="text/plain" data-nova-consent="analytics"` are activated only after consent.
- Footer link "Cookie settings" reopens the dialog (`<dialog>`, keyboard + screen-reader friendly).
- Privacy policy page pattern (TH/EN) aligned with PDPA.
- Revisit Complianz if many third-party scripts are added later (Pixel, chat widgets).
- Accept: no analytics cookie before consent; reject persists; reopen works; Lighthouse a11y ≥ 95 with banner open.

## 4. Seo (replaces Yoast SEO)
- Core sitemap (`/wp-sitemap.xml`) kept; exclude testimonials, users; add images.
- Per-post fields (title, description, noindex, canonical, OG image) in a block-editor sidebar panel (`PluginDocumentSettingPanel`, registered meta).
- Output: `<title>` template, meta description, canonical, Open Graph + Twitter cards (LINE/Facebook preview), hreflang already from Polylang.
- JSON-LD: Organization (from Settings → Nova), WebSite + SearchAction, Article/BlogPosting, BreadcrumbList, Service, CreativeWork for projects.
- Import Yoast meta (`_yoast_wpseo_title`, `_yoast_wpseo_metadesc`) once, then deactivate Yoast.
- Accept: Rich Results Test passes on home/post/service; no duplicate tags; LINE preview shows image + title.

## 5. ActivityLog (replaces Simple History)
- Custom table `{prefix}nova_activity` (time, user, IP hash, action, object type/id, summary).
- Events: login ok/failed/lockout, post publish/update/trash, plugin/theme activate/deactivate/update, option changes in a whitelist, user role changes, Nova settings saved.
- Admin page with filters + CSV export; retention 180 days via daily cron.
- Accept: each event type appears once per action; table purged after retention.

## How we will build it
- One shared spec here + task sheet per round in `tasks/`.
- Round 1 (1–3): agy writes LoginGuard + Consent (PHP + small JS), Codex writes Images; Claude reviews, tests in Docker + browser, then removes the replaced plugins from `scripts/setup.sh`.
- Round 2 (4–5): Codex writes Seo (editor sidebar is React/JS), agy writes ActivityLog.
