# Nova — shared design contract

Single source of truth for everyone working on this repo (Claude, Codex, agy).
If a task sheet and this file disagree, this file wins — report the conflict.

## Stack
- WordPress **7.1.5**, PHP **8.4** (Docker image `wordpress:7.1.5-php8.4-apache`), MariaDB 11.4, Redis 7.
- Everything free / GPL. No premium plugins, no paid APIs, no CDN fonts (self-hosted only).
- Site: company website + blog, bilingual **Thai (default, `th`) + English (`en`)** via Polylang (free).
- Placeholder brand: **Nova Studio** — a digital product & web studio in Bangkok. Easy to rebrand: name, colors, logo all come from theme.json / Site Editor / Nova Settings.

## Repo layout
```
wp-content/themes/nova/        block theme (Codex)
wp-content/plugins/nova-core/  site plugin: CPTs, settings, bindings, hardening (agy)
scripts/                       setup.sh (Claude), seed-content.php (agy)
content/images/                generated images (Codex)
docs/DESIGN.md                 this file
tasks/                         task sheets
```

## Theme `nova` (text domain `nova`)
- Block theme, `theme.json` version 3, no build step, no jQuery, no page builder.
- `style.css` header: Theme Name: Nova, Requires at least: 7.0, Requires PHP: 8.3, Text Domain: nova, License GPLv2 or later.
- Font: **IBM Plex Sans Thai** self-hosted, files already in `assets/fonts/` (do not rename):
  `ibm-plex-sans-thai-{thai,latin}-{400,600,700}-normal.woff2`. Font family slug `plex-thai`. Body 400, headings 600/700.
- Palette (slug → hex):
  | slug | hex | use |
  |---|---|---|
  | base | #FFFFFF | page background |
  | base-2 | #F5F7FA | alt section background |
  | contrast | #0F172A | main text, dark sections |
  | contrast-2 | #475569 | muted text |
  | primary | #2563EB | links, buttons |
  | primary-dark | #1D4ED8 | button hover |
  | accent | #F59E0B | highlights, badges |
  | border | #E2E8F0 | borders, dividers |
- One style variation `styles/dark.json` (dark background, same slugs).
- Layout: contentSize 760px, wideSize 1200px. Fluid typography on. Spacing scale slugs 20–80.
- Thai text needs line-height ≥ 1.7 for body.

### Templates (`templates/`)
`index, home, front-page, single, page, archive, search, 404, single-nova_service, archive-nova_service, single-nova_project, archive-nova_project, taxonomy-nova_project_type`

### Template parts (`parts/`)
`header` (site logo/title, navigation, language switcher area, CTA button), `footer` (company info via bindings, nav, copyright).

### Patterns (`patterns/*.php`, slug `nova/<name>`, category `nova`)
| slug | content |
|---|---|
| nova/hero | big headline, sub text, 2 buttons, image |
| nova/stats | 4 numbers row |
| nova/services-grid | Query Loop of `nova_service`, 3 columns, featured image + title + excerpt |
| nova/projects-grid | Query Loop of `nova_project`, 2–3 columns |
| nova/testimonials | Query Loop of `nova_testimonial`, quote + bindings for role |
| nova/logos | row of client logos placeholder |
| nova/faq | `core/details` blocks |
| nova/cta | full-width primary background call to action |
| nova/latest-posts | Query Loop of 3 latest posts |
| nova/contact | heading + `[nova_contact]` shortcode + company info |
| nova/page-about, nova/page-services, nova/page-contact | full page patterns (`Block Types: core/post-content`, `Post Types: page`) |

All user-visible strings in patterns go through `esc_html_e()`/`esc_html__()` with domain `nova` (English source strings; Thai comes from translation/seed content).

## Plugin `nova-core` (text domain `nova-core`, namespace `Nova\Core`)
PHP 8.3+, `declare(strict_types=1);`, PSR-4 under `src/`, no Composer dependencies at runtime (plain autoloader in main file).

### Post types (all `show_in_rest: true`, translatable in Polylang)
| post type | rewrite slug | public | archive | supports | taxonomy |
|---|---|---|---|---|---|
| `nova_service` | `services` | yes | yes | title, editor, excerpt, thumbnail, page-attributes, custom-fields | — |
| `nova_project` | `projects` | yes | yes | title, editor, excerpt, thumbnail, custom-fields | `nova_project_type` (hierarchical, slug `project-type`) |
| `nova_testimonial` | — | no (show_ui yes) | no | title, editor, thumbnail, custom-fields | — |

### Post meta (registered, `show_in_rest`, single, sanitized)
- `nova_service`: `nova_icon` (string, dashicon-like name), `nova_price_from` (string)
- `nova_project`: `nova_client` (string), `nova_year` (integer), `nova_url` (url)
- `nova_testimonial`: `nova_author_role` (string), `nova_rating` (integer 1–5)

### Block bindings sources
- `nova/meta` — args `{ "key": "<meta key above>" }` → value of that meta for the current post.
- `nova/company` — args `{ "key": "<field>" }` → field from Nova Settings.

### Nova Settings (Nova → Company info)
Option `nova_company` (array): `name, tagline, phone, email, address, line_id, facebook, instagram, linkedin, map_url`. Sanitized, escaped on output.
Shortcode `[nova_company key="phone"]`.

### Contact
Shortcode `[nova_contact]` → renders Contact Form 7 form whose ID is in option `nova_contact_form_id`; if CF7 inactive or ID missing, renders a mailto link using company email.

### Hardening / ops (filterable, each can be disabled with a filter `nova_core_feature_<name>` returning false)
- disable XML-RPC, remove generator meta, block `?author=N` enumeration, hide `/wp/v2/users` from anonymous REST.
- security headers: `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options: SAMEORIGIN`, `Permissions-Policy`.
- SMTP: if constants `SMTP_HOST`/`SMTP_PORT` defined, configure PHPMailer (local → Mailpit).

## Free plugins installed by setup (`scripts/setup.sh`)
| area | active | installed, inactive (needs account / prod config) |
|---|---|---|
| Language | Polylang | |
| SEO | Yoast SEO, Redirection | Site Kit by Google (Analytics/Search Console) |
| Forms | Contact Form 7, Flamingo (stores submissions) | |
| Speed | Redis Object Cache, WP Super Cache, EWWW Image Optimizer (WebP) | |
| Security | Limit Login Attempts Reloaded, Two Factor | Wordfence |
| Backup | UpdraftPlus | |
| Email | (local: nova-core → Mailpit) | FluentSMTP (production SMTP) |
| PDPA / cookies | Complianz | |
| Editing | Yoast Duplicate Post, Safe SVG, Icon Block, Create Block Theme | |
| Ops | Simple History (activity log), Query Monitor (local only) | |

## Images (`content/images/`)
Generated by Codex, consistent style. Web copies: JPEG, long edge 1600px, ≤ 250KB.
`hero.jpg` (16:9), `service-{1..4}.jpg` (4:3), `project-{1..4}.jpg` (4:3), `post-{1..3}.jpg` (16:9), `about.jpg` (4:3).
