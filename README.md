# Nova — WordPress 7.1 company site template (TH/EN)

Free-only, fast and hardened WordPress starter: custom block theme **nova** (Visual 2.0 "Bangkok after dark"), site plugin **nova-core** with our own page cache, SEO, security, PDPA consent and audit log, and a hardened Docker stack.
Design and decisions: [docs/VISUAL.md](docs/VISUAL.md) · [docs/DECISIONS.md](docs/DECISIONS.md) (current truth) · [docs/DESIGN.md](docs/DESIGN.md) · [docs/ROADMAP.md](docs/ROADMAP.md)

## Scores (local Docker, Lighthouse 12.8, median of 3)
| page | mobile | desktop | LCP mobile | CLS | TTFB (cache hit) |
|---|---|---|---|---|---|
| `/` (TH) | 97 | 100 | 2.46 s | 0.003 | 14 ms |
| `/en/` | 98 | 100 | 2.13 s | 0.000 | 10 ms |
Accessibility 100, Best Practices 100 on all; SEO 100 when indexing is on (local is `noindex` on purpose).
`bash scripts/lighthouse.sh 3` re-measures. `bash scripts/security-check.sh` runs 59 black-box security/cache/backup checks (all pass).

## Run locally (Docker Desktop)
```powershell
Copy-Item .env.example .env      # then set strong passwords (incl. REDIS_PASSWORD)
docker compose up -d --build
docker compose run --rm wpcli sh /scripts/setup.sh                    # core, plugins, theme, cache, WebP, settings
docker compose run --rm wpcli wp eval-file /scripts/seed-content.php  # TH/EN demo content (idempotent)
```
| URL | what |
|---|---|
| http://localhost:8080 | site (Thai) — `/en/` English |
| http://localhost:8080/wp-admin | admin (user/pass in `.env`) |
| http://localhost:8025 | Mailpit — every email the site sends |
| http://localhost:8081 | phpMyAdmin: `docker compose --profile tools up -d phpmyadmin` |

## What nova-core does (own code instead of freemium plugins)
| module | replaces | where |
|---|---|---|
| PageCache | WP Super Cache | Redis full-page cache served before WordPress loads (≈3 ms in-container); purges on any content change; admin bar "Purge page cache"; `wp nova cache purge|status|install` |
| Performance | — | CF7 assets only on form pages, no emoji/embed/jQuery bloat, minified CSS inlined, per-language font preloads, hero LCP preload, prerender on tap |
| Images | EWWW | WebP sub-sizes (q78, metadata stripped); `wp nova images regenerate` |
| Seo | Yoast SEO | titles, descriptions, canonical, robots, Open Graph/Twitter, JSON-LD graph, core sitemaps, editor sidebar panel; Nova → SEO; `wp nova seo check /path` |
| Csp | — | hash-based Content-Security-Policy (no `unsafe-inline` scripts), cache-safe; reports at `/wp-json/nova/v1/csp-report` |
| Hardening | — | usernames hidden, XML-RPC/pingbacks off, comments closed, app passwords off, version leaks removed, upload limits, security.txt, Site Health checks, auto-updates |
| LoginGuard | Limit Login Attempts | IP lockouts (5 → 15 min, escalation 24 h), account-attack alerts, 2FA enforced for admins in production; Nova → Security |
| FormShield | — | Contact Form 7 anti-spam: honeypot, time trap, link + rate limits |
| Consent | Complianz | PDPA cookie banner TH/EN, Google Consent Mode v2, consent log + CSV; Nova → Cookies & PDPA |
| ActivityLog | Simple History | Nova → Activity log: logins, content, plugins, settings, security events; CSV; 180-day retention |
| Backups + `backup` container | UpdraftPlus | nightly database + wp-content backup, test-restored every time, encrypted/off-site optional; Nova → Backups, Site Health, e-mail alert (see **Backups**) |
Kept (free, good): Polylang, Contact Form 7, Flamingo, Redis Object Cache, Redirection, Two Factor, Safe SVG, Icon Block, Create Block Theme, Duplicate Post, Query Monitor (local). Installed but off: Site Kit, FluentSMTP, Wordfence.
Every module can be switched off: `add_filter( 'nova_core_module_<slug>', '__return_false' );`.

## Admin: everything under one **Nova** menu
Overview (status of every area) · Company info · Speed & cache · SEO · Security · Backups · Cookies & PDPA · Activity log.
Old links (`options-general.php?page=nova-*`, `tools.php?page=nova-activity`) redirect automatically.

## Security layers
- **Edge (Apache, `docker/wordpress/nova.conf`)**: version hidden, no directory listing, sensitive files/backups/dotfiles denied, no PHP in uploads, no direct PHP in internals, `?author=` blocked, HSTS (HTTPS), security headers on every response, brotli.
- **PHP (`docker/php.ini`)**: dangerous functions disabled, no error display, OPcache.
- **WordPress (nova-core)**: CSP, LoginGuard, 2FA enforcement, Hardening, FormShield, ActivityLog, file editor off.
- **Containers**: DB/Redis not published, Redis password + memory cap, web bound to localhost, `no-new-privileges`, dropped capabilities, production override with read-only code.
- **Backups**: separate read-only-root container; the web container sees only a read-only status file, never the backups.

## Backups
The `backup` container (`docker/backup/nova-backup.sh`) does it; no plugin, nothing to click.
- Every night at `BACKUP_TIME` (03:00, `TZ` Asia/Bangkok): the database (`mariadb-dump`, one consistent transaction) and `wp-content` (uploads, plugins, languages, drop-ins) go to `./backups/YYYYmmdd-HHMMSS/`. The theme and nova-core are not in it: they are in git.
- **Every backup is test-restored** into a throwaway MariaDB before it counts; files carry `SHA256SUMS`.
- Kept: 7 daily, 4 weekly, 6 monthly; manual and pre-restore backups 30 days. Change in `.env` (see `.env.example`).
- Nova → Backups, the Overview card and Site Health show the state; the admin gets an e-mail when a backup fails or none ran for 36 hours. WordPress cannot start, delete or restore backups.

```bash
bash scripts/backup.sh now                # back up now
bash scripts/backup.sh list
bash scripts/backup.sh verify [NAME]      # checksums + test restore (newest by default)
bash scripts/backup.sh restore NAME       # asks, backs up the current site first, then restores
bash scripts/backup.sh logs
```
Restoring a production backup on another address (e.g. locally): add `--migrate-url` to replace the URLs with `WP_URL`.

**Encryption** (do it together with the off-site copy): `docker compose run --rm --no-deps backup age-keygen` prints a key pair. Keep the whole output (the private key `AGE-SECRET-KEY-1…`) in a password manager, **not on the server**; put only the public key in `.env` as `BACKUP_AGE_RECIPIENTS=age1…` and run `docker compose up -d backup`. Verify or restore with `--identity key.txt`. Losing the private key means losing those backups.

**Off-site copy**: copy `.env.backup.example` to `.env.backup`, fill in one remote (S3/R2/B2/Wasabi, SFTP or Google Drive), set `BACKUP_RCLONE_REMOTE=offsite:<bucket>/nova` in `.env`, `docker compose up -d backup`. Remote files are never overwritten or deleted, so a wiped server cannot wipe them; expire old ones with the bucket's lifecycle rules (or `BACKUP_REMOTE_KEEP_DAYS`). If the provider allows it, give the key write access without delete.

`.env` itself is not backed up: keep a copy in your password manager.

## Going to production
1. `.env`: `WP_ENV=production`, `WP_URL=https://your-domain`, `FORCE_SSL_ADMIN=true`, a non-`admin` `WP_ADMIN_USER`, new strong passwords, `SMTP_HOST/SMTP_PORT` (or configure FluentSMTP).
2. `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build` behind an HTTPS reverse proxy (Caddy/Traefik/Cloudflare Tunnel). Behind a proxy on another host, add `define('NOVA_TRUSTED_PROXIES','<proxy ip/cidr>');` to `WORDPRESS_CONFIG_EXTRA`.
3. `docker compose run --rm wpcli sh /scripts/setup.sh` (sets indexing on in production, refuses user `admin`).
4. Log in → enroll Two Factor (enforced for administrators in production; keep the backup codes). Recovery: `wp user meta delete <id> _two_factor_enabled_providers`.
5. Backups: `BACKUP_DIR` on a folder outside the project (another disk if possible), an age key and an off-site copy (see **Backups**); add `COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml` to `.env` so `scripts/backup.sh` uses the production override. Restore one backup on a spare machine once, so you know it works.
6. Privacy policy (TH/EN) is in `content/legal/*.md`: fill every ‹…› placeholder (legal name, registration no., DPO, hosting/email providers, server country, log retention), run `python scripts/dev/build-legal.py`, then `docker compose run --rm -e NOVA_SEED_REFRESH_LEGAL=1 wpcli wp eval-file /scripts/seed-content.php` (updates only the privacy pages) — or edit the pages in WordPress. Have a lawyer review it. Site Kit if you want Analytics (add its domains via the `nova_csp_directives` filter).
7. Run `bash scripts/security-check.sh https://your-domain` and Lighthouse again.

## Repo layout
```
docker/                       custom WP image (phpredis, brotli), Apache + PHP hardening, backup/ container
docker-compose.yml            local stack; docker-compose.prod.yml = production override
wp-content/themes/nova/        block theme
wp-content/plugins/nova-core/  site plugin (src/ modules, dropins/advanced-cache.php, assets/)
scripts/                      setup.sh, seed-content.php, backup.sh, security-check.sh, lighthouse.sh, dev/
backups/                      backup sets (git-ignored; BACKUP_DIR)
docs/                         VISUAL, DESIGN, DECISIONS, ROADMAP, V3-PLAN
tasks/                        task sheets used to build this with Codex / agy
```
