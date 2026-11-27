# Task 01 — Block theme `nova` (Codex)

## Goal
A complete, production-quality WordPress 7.1 block theme in `wp-content/themes/nova/` that matches `docs/DESIGN.md` exactly: modern, clean company site + blog, works in Site Editor, mobile-first, accessible (WCAG 2.2 AA contrast, focus styles, skip link from core), fast (no JS of our own unless essential).

## Scope (only these files)
- `wp-content/themes/nova/**` except `assets/fonts/*.woff2` (already provided, do not rename or delete).
- Do NOT touch `wp-content/plugins/**`, `scripts/**`, `content/**`, `docker*`.

## Must contain
1. `style.css` (header per DESIGN.md + small CSS that theme.json cannot express), `theme.json` v3, `functions.php` (enqueue `style.css` on front + editor, register pattern category `nova`, `load_theme_textdomain`), `screenshot.png` is NOT required.
2. `theme.json`: palette, gradients (2), font family `plex-thai` with `fontFace` pointing at `file:./assets/fonts/...` (thai + latin subsets via `unicodeRange`: thai `U+0E01-0E5B, U+200C-200D, U+25CC`; latin the standard basic Latin range), font sizes (fluid, small→xx-large), spacing scale, shadows (2), layout sizes, element styles (link, button, heading, caption), block styles for core/button, core/navigation, core/quote, core/details, core/post-title, core/query-pagination, core/separator. Body line-height 1.75, headings 1.3. `settings.appearanceTools: true`, `useRootPaddingAwareAlignments: true`, custom colors allowed.
3. `styles/dark.json` style variation.
4. Templates listed in DESIGN.md. Rules:
   - `front-page.html` = header part + `core/post-content` (align full, layout constrained) + footer part. The home page content itself comes from the page (seeded per language), NOT hard-coded in the template.
   - `page.html` hides the title when the page content starts with a full-width cover/group? No — keep it simple: show title in a `base-2` band, then content.
   - `single.html`: featured image, title, date + author + categories, content, tags, post navigation, comments.
   - `home.html` / `archive.html` / `search.html`: Query Loop grid (3 cols desktop, 1 col mobile) with featured image, title, excerpt, date; pagination; no-results block.
   - `single-nova_service.html`: title band, content, CTA pattern. `single-nova_project.html`: hero image, meta row using block bindings (`nova/meta` keys `nova_client`, `nova_year`), content, back link.
   - archives for CPTs use grid query loops of that post type (`"inherit": true`).
   - `404.html` with search block and link home.
5. Parts: `header.html` — sticky top bar: site logo + site title, `core/navigation` (`overlayMenu: "mobile"`, no `ref`), a Polylang language switcher block `<!-- wp:polylang/language-switcher {"dropdown":false,"show_names":true,"show_flags":false} /-->` wrapped in a group (if the block is missing WP just skips it), and a primary button linking to `/contact/`. `footer.html` — `contrast` background, 4 columns: brand + tagline (bindings `nova/company` key `tagline`), contact (bindings keys `phone`, `email`, `address`), quick links (`core/navigation` with `overlayMenu: never`), social; bottom row copyright with current year via `core/paragraph` text "© Nova Studio" (editable).
   Block bindings markup example: `<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"nova/company","args":{"key":"phone"}}}}} --><p>+66 2 000 0000</p><!-- /wp:paragraph -->` (placeholder text is shown if the source is missing).
6. Patterns in `patterns/` for every slug in DESIGN.md with proper headers (`Title`, `Slug`, `Categories: nova`, `Keywords`, `Viewport Width: 1400`, and `Block Types`/`Post Types` for page patterns). Query-loop patterns use `"postType":"nova_service"` etc. Testimonials show the role via `nova/meta` binding on `nova_author_role`. Images in patterns: reference `get_theme_file_uri('assets/images/placeholder.svg')` — create one neutral SVG placeholder (16:9, `border` colored, no text).
7. `languages/th.po` — Thai translations for every string you wrap in `__()`/`esc_html_e()` (natural Thai, business tone). Header must be valid gettext. Lead will compile the `.mo`.
8. `readme.txt` (WP theme readme format, fonts credited under SIL OFL 1.1 — `assets/fonts/OFL.txt` is present).

## Design direction
Confident, airy, modern studio: generous whitespace (sections `spacing|70`+ vertical padding), large headings, rounded corners 12px on cards/images, subtle shadow on cards, hover lift on cards (CSS `transform: translateY(-4px)` with `prefers-reduced-motion` guard), alternating `base` / `base-2` sections, one `contrast` dark section for stats/CTA. No stock-looking gradients everywhere — primary blue used sparingly.

## Acceptance
- Every `.html` template/part is valid block markup (balanced `<!-- wp:x -->`/`<!-- /wp:x -->`, valid JSON in attributes). Write a small Node script `wp-content/themes/nova/tools/validate-blocks.mjs` (no dependencies) that parses all `templates/*.html`, `parts/*.html`, and the HTML portions of `patterns/*.php`, checks comment balance + `JSON.parse` of every attribute object, and exits non-zero on any error. Run it with `node` and make it pass.
- `theme.json` and `styles/dark.json` parse as JSON (`node -e`), version 3.
- Every slug, palette slug, meta key, template name matches DESIGN.md.
- No PHP on host — you cannot run `php -l`; be careful with syntax; lead will lint in Docker.

## Deliver
List of files, decisions worth knowing, output of the validator, anything you could not verify. Do not commit.
