# Task 05 — Redesign patterns + seeded page content (agy)

Read `docs/VISUAL.md` (the contract — class names, palette slugs, direction) then `docs/DESIGN.md` and `AGENTS.md`.
Another agent (Codex) is building the CSS/JS for every class in VISUAL.md in parallel, inside the theme (`theme.json`, `style.css`, `assets/**`, `parts/**`, `templates/**`, `functions.php`, `languages/th.po`). **Do not touch those files.** You only write markup that uses the classes. Write files with your file tools. No PHP on host, no network.

## Scope (only these files)
1. `wp-content/themes/nova/patterns/*.php` — rewrite all 13 patterns to the Visual 2.0 look, and add new ones: `nova/hero-night`, `nova/logo-marquee`, `nova/process-route`, `nova/split-intro`, `nova/cta-ring`. Keep existing slugs working (same slugs, new markup). Strings via `esc_html_e( '...', 'nova' )` (English source).
2. `wp-content/themes/nova/languages/th-patterns.po` — NEW file with Thai translations for every new pattern string (lead merges it into th.po). Do not edit `th.po`.
3. `scripts/seed-content.php`:
   - Rebuild the page content (block markup) for both languages of: Home, About, Service overview, Contact, using the new design. Thai and English versions must be equally polished (real copy, not translated-sounding).
   - Add a refresh mode: when env `NOVA_SEED_REFRESH=1` (`getenv`), update `post_content` of these 8 existing seeded pages (found by slug + language) instead of skipping them. Without the env var, behaviour stays as now (idempotent create).
   - Import two new images `hero-night.jpg`, `studio-night.jpg` (same import mechanism; skip if missing) and use them: hero-night in the home hero `nova-frame`, studio-night on About.
   - Keep everything else (CPTs, posts, nav, CF7, Polylang settings) unchanged.

## Home page — section order (both languages)
1. **Hero** — full group `nova-hero` + `backgroundColor":"night"`, `nova-split` columns: left = `nova-eyebrow` ("เปิดรับโปรเจกต์ใหม่ ไตรมาส 1/2027" / "Booking new projects for Q1 2027"), H1 `nova-display` with ONE key phrase in `<mark class="nova-accent-text">`, `nova-lead`, buttons `is-style-glow` + `is-style-ghost-light`; right = image `hero-night.jpg` with class `nova-frame` + a `nova-float-chip` group ("+42% conversion · Siam Retail" style). Whole hero content `nova-stagger`.
2. **Logo marquee** — `nova-section-night` (`night-2` bg) thin strip, `nova-marquee` group of 8 fictional client wordmarks as plain text paragraphs (styled small, muted) — no images.
3. **Services** — `nova-split` intro (H2 left, lead right), then Query Loop `nova_service` with `className: nova-bento`, each card a group `nova-spotlight` (featured image, title, excerpt, "ดูรายละเอียด →" link via read-more block). Wrap section `nova-reveal`.
4. **Stats** — `nova-section-night`, 4 columns of `nova-counter` paragraphs (big, `display`-ish size) + label under each. Values: 120+ projects, 98% retention, 7 ปี/years, 95+ Lighthouse.
5. **Projects** — `base-2`, intro + Query Loop `nova_project` (4, 2 columns) cards `nova-media-zoom` with project type terms + title + client binding (`nova/meta` `nova_client`), link "ดูผลงานทั้งหมด" to `/projects/`.
6. **Process** — `nova-route` with 4 `nova-route__stop` (Discover, Design, Build, Grow — Thai: สำรวจ, ออกแบบ, พัฒนา, เติบโต) each with number, title, 1–2 sentences.
7. **Testimonials** — `nova-section-night`, Query Loop `nova_testimonial` with `className: nova-marquee`, cards `nova-glass` with quote (post-content), title (name), `nova/meta` role binding.
8. **FAQ** — `nova-split`: left H2 + text + contact link, right 5 `core/details`.
9. **Latest posts** — 3 posts, cards with date, title, excerpt; link to blog page.
10. **CTA** — `nova-cta-ring` inside `nova-section-night`: big heading, lead, glow button to contact page, small line with phone via `[nova_company key="phone"]`.

## Other pages
- **About**: `nova-hero nova-hero--short` title band; story in `nova-split`; values as 3 `nova-spotlight` cards with distinct content (not icon-title-blurb clones — vary with a number or a short quote); `studio-night.jpg` in `nova-frame`; stats counters; team culture text; CTA ring.
- **Service overview**: short hero; bento services query loop; `nova-route` process; pricing hints ("เริ่มต้น" ranges) as 3 `nova-glass` cards; FAQ; CTA ring.
- **Contact**: short hero; `nova-split` with left = company info (shortcodes, LINE id, map link) inside `nova-glass`, right = `[nova_contact]` in a `nova-glass` panel; small FAQ.

## Markup rules
- Valid block markup only: every block comment balanced, attributes valid JSON, the saved HTML must match what the block would save (classes from attributes appear in the HTML: e.g. `{"className":"nova-reveal","backgroundColor":"night"}` → `class="wp-block-group nova-reveal has-night-background-color has-background"`). Invalid markup shows "This block contains unexpected content" in the editor — avoid it: prefer simple core blocks (group, columns, heading, paragraph, image, buttons, query, post-template, post-title, post-excerpt, post-featured-image, post-date, post-terms, read-more, details, shortcode).
- Palette slugs only from VISUAL.md. No inline hex colors. No inline styles except spacing presets (`var:preset|spacing|NN`) and border radius.
- Images: `wp:image` with `id` + `sizeSlug":"large"` and `<img src=... class="wp-image-ID"/>` — in the seed use the imported attachment IDs/URLs; in patterns use `get_theme_file_uri('assets/images/placeholder.svg')`.
- Headings: one H1 per page (hero), then H2 per section, H3 in cards. Buttons: real `href`s (use `get_permalink` of the translated page in the seed).
- Write a node check (scratch, not committed) that validates block comment balance + JSON for the patterns and for the markup strings in the seed (as you did last time) and run it.

## Deliver
Files changed, sections per page, node check output, any class from VISUAL.md you needed but that seemed missing (the lead coordinates). Do not commit.
