# Nova — WordPress 7.1 company site template (TH/EN)

Free-only WordPress starter: custom block theme **nova**, site plugin **nova-core**, 21 free plugins, bilingual Thai/English sample content. Design contract: [docs/DESIGN.md](docs/DESIGN.md).

## Run locally (Docker Desktop required)

```powershell
Copy-Item .env.example .env      # then put real passwords in .env
docker compose up -d
docker compose run --rm wpcli sh /scripts/setup.sh                 # core, plugins, theme, cache
docker compose run --rm wpcli wp eval-file /scripts/seed-content.php   # TH/EN sample content (safe to rerun)
```

| URL | what |
|---|---|
| http://localhost:8080 | site (Thai) — `/en/` English |
| http://localhost:8080/wp-admin | admin (user/pass in `.env`) |
| http://localhost:8025 | Mailpit — every email the site sends |
| http://localhost:8081 | phpMyAdmin (`docker compose --profile tools up -d phpmyadmin`) |

## Where to change things
- Colors, fonts, spacing: **Appearance → Editor → Styles** (or `wp-content/themes/nova/theme.json`). A dark style variation is included.
- Header / footer / templates: **Appearance → Editor**. Menus per language: Editor → Navigation ("Main TH", "Main EN").
- Company name, phone, email, address, social links: **Settings → Nova** (shown in footer via block bindings; `[nova_company key="phone"]` works anywhere).
- Services / Projects / Testimonials: their own admin menus. Projects have Client, Year, URL fields.
- Reusable sections: block inserter → Patterns → **Nova** (hero, stats, services, projects, testimonials, FAQ, CTA, contact…).
- Contact form: Contact → Contact Forms (CF7). Submissions are stored in Flamingo.

## Going to production — checklist
1. New `.env` with strong passwords; `WP_ENV=production`; `blog_public=1` (Settings → Reading).
2. Activate and configure the installed-but-off plugins: **FluentSMTP** (real mail), **Site Kit** (Analytics/Search Console), **Wordfence** (optional).
3. Query Monitor is turned off automatically when `WP_ENV` ≠ `local`.
4. Complianz: run its wizard for the cookie banner / PDPA text.
5. UpdraftPlus: set a remote backup destination (Google Drive etc. are free).
6. Put HTTPS in front (Caddy / Cloudflare / host panel). WP Super Cache: enable "Caching On".

## Repo layout
```
docker-compose.yml   WordPress 7.1.5 (PHP 8.4) + MariaDB 11.4 + Redis + Mailpit
wp-content/themes/nova/        block theme (theme.json v3, 13 templates, 13 patterns, TH translation)
wp-content/plugins/nova-core/  CPTs, meta, block bindings, settings, shortcodes, Polylang glue, hardening, SMTP
scripts/setup.sh               install core + free plugins (idempotent)
scripts/seed-content.php       bilingual demo content (idempotent)
content/images/                demo images (AI-generated, original)
tasks/                         task sheets used to build this with Codex / agy
```
