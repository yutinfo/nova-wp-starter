# Task 03 — Plugin `nova-core` + bilingual seed content (agy)

Read `docs/DESIGN.md` and `AGENTS.md` first. Write files with your file tools, not shell redirection.
Others are editing `wp-content/themes/nova/` and `content/images/` in parallel — do not touch them.
No PHP on host and no network: you cannot run PHP. Be careful with syntax; the lead lints and runs everything in Docker afterwards. You may run `node` for quick checks if useful.

## Part A — `wp-content/plugins/nova-core/`
Implement everything under "Plugin nova-core" in DESIGN.md:
- `nova-core.php` (plugin header: Plugin Name: Nova Core, Requires at least: 7.0, Requires PHP: 8.3, Text Domain: nova-core, License: GPLv2 or later), tiny PSR-4 autoloader for `Nova\Core\` → `src/`, bootstrap a `Plugin` class.
- `src/PostTypes.php` — 3 CPTs + taxonomy exactly per the table, labels translatable, `menu_icon` dashicons, flush rewrite rules on activation (register then flush in activation hook).
- `src/Meta.php` — `register_post_meta` for each key with type, `single`, `show_in_rest`, `sanitize_callback`, `auth_callback` (`edit_posts`). `nova_rating` clamped 1–5. `nova_url` via `esc_url_raw`.
- `src/Bindings.php` — `register_block_bindings_source` for `nova/meta` (only allows the 7 known keys; uses `$block_instance->context['postId']` falling back to `get_the_ID()`; `uses_context: ['postId','postType']`) and `nova/company`. Return escaped plain strings.
- `src/Settings.php` — Settings → Nova page using Settings API: option `nova_company` with the 10 fields, `register_setting` with sanitize callback (text fields `sanitize_text_field`, email `sanitize_email`, URLs `esc_url_raw`, address `sanitize_textarea_field`), `show_in_rest` schema. Defaults: name "Nova Studio", tagline "We design and build digital products that grow your business.", phone "+66 2 123 4567", email "hello@novastudio.test", address "123 Sukhumvit Rd, Khlong Toei, Bangkok 10110". Helper `Settings::get(string $key): string`.
- `src/Shortcodes.php` — `[nova_company key=".."]` and `[nova_contact]` per DESIGN.md.
- `src/Polylang.php` — filters `pll_get_post_types` / `pll_get_taxonomies` to make the CPTs + taxonomy translatable; register company fields `name`, `tagline`, `address` as Polylang strings (`pll_register_string`) and translate them in `Settings::get` with `pll__()` when available.
- `src/Hardening.php` — the hardening list, each feature behind `apply_filters("nova_core_feature_{$name}", true)`. Do not break the block editor or logged-in REST.
- `src/Mail.php` — `phpmailer_init` SMTP config from constants when defined; set `From` to company email if it is valid.
- `uninstall.php` — delete `nova_company`, `nova_contact_form_id` options.
- `languages/nova-core-th.po` — Thai translations for admin/UI strings.
- `readme.txt`.

## Part B — `scripts/seed-content.php` (run by lead via `wp eval-file /scripts/seed-content.php` inside the `wpcli` container, after Polylang, CF7 and nova-core are active and theme `nova` is active)
Idempotent (safe to run twice: look up by slug + language before inserting; store a marker option `nova_seeded_version`). Steps:
1. Polylang languages: ensure `th` (Thai, locale `th`, flag `th`, default, order 0) and `en` (English, locale `en_US`, flag `us`, order 1) exist via `PLL()->model->add_language([...])` — check `PLL()->model->get_language()` first. Set default language th. Assign Thai to any existing content without language (`PLL()->model->set_language_in_mass()` or per post).
2. Import images from `/content/images/*.jpg` into the Media Library once (`media_handle_sideload` after copying to a temp file; require `wp-admin/includes/{file,media,image}.php`). Keep a map filename → attachment ID. Skip silently if a file is missing.
3. Create for each language and link translations with `pll_set_post_language()` + `pll_save_post_translations()`:
   - Pages (ASCII slugs; `services` and `projects` are reserved for the CPT archives): th `home`, `about`, `service-overview`, `contact`, `blog`; en `home-en`, `about-us`, `service-overview-en`, `contact-us`, `news`.
   - Page content = real block markup (not shortcode soup) written in that language. Home: hero (with `hero.jpg`), stats, services grid (Query Loop `nova_service`), projects grid, testimonials, FAQ (4 Q&A), latest posts, CTA. About: story, values (3 columns), team photo `about.jpg`, CTA. Service overview: intro + services query loop + process steps (4) + FAQ. Contact: intro, `[nova_contact]` in a `core/shortcode` block, company info shortcodes, embedded map link (no iframe). Use palette slugs from DESIGN.md (`backgroundColor":"base-2"` etc.). Query Loop blocks must work on a translated site (Polylang filters queries by current language — don't hard-code IDs).
   - 4 `nova_service` (Web Design, Mobile App, Branding, Digital Marketing) with excerpt, 3-paragraph content, featured image `service-N.jpg`, meta `nova_icon`, `nova_price_from` (e.g. "เริ่มต้น 45,000 บาท" / "From THB 45,000"), `menu_order` 1–4.
   - 4 `nova_project` with client, year (2024–2026), url `https://example.com/...`, featured image `project-N.jpg`, terms in `nova_project_type` (Website, Mobile App, E-commerce) — terms translated too.
   - 3 `nova_testimonial` with role + rating 5.
   - 3 blog posts per language with categories (ข่าวสาร/News, บทความ/Insights), tags, featured `post-N.jpg`, ~400 words each, useful content about web/digital topics, proper headings and lists.
   Thai text must read naturally (not machine-translated tone). English is the parallel version.
4. Settings: `show_on_front=page`, `page_on_front` = Thai Home (Polylang handles the English front page through translation), `page_for_posts` = Thai Blog page (English translation linked), `blogname` "Nova Studio", `blogdescription` Thai tagline, `timezone_string` Asia/Bangkok, `date_format` `j F Y`, permalinks `/%postname%/` then `flush_rewrite_rules()`.
5. Contact Form 7: create one form (if `nova_contact_form_id` not set) with fields name, email, phone, subject, message, acceptance (PDPA consent text, bilingual label "ยินยอมให้เก็บข้อมูลเพื่อติดต่อกลับ / I agree to be contacted"), mail to company email; save its ID to `nova_contact_form_id`. Use `WPCF7_ContactForm::get_template()` then set properties and `save()`.
6. Navigation: create two `wp_navigation` posts ("Main TH", "Main EN") containing `core/navigation-link` blocks to the pages of that language (+ the `nova_service` archive `/services/` and `/projects/` style links). Store IDs in option `nova_nav_ids` (`['th'=>..,'en'=>..]`). (Lead will wire them to the header.)
7. Polylang strings translations for company `tagline` in English if Polylang API allows; otherwise skip and note it.
8. Echo a short summary (`WP_CLI::success` when `class_exists('WP_CLI')`).

Defensive: every Polylang call guarded by `function_exists`, wrap each step so one failure logs `WP_CLI::warning` and continues.

## Acceptance (what the lead will check in Docker)
- `php -l` passes on every PHP file; plugin activates with no notices under `WP_DEBUG`.
- After seed: both languages exist, `/` shows Thai home, `/en/` English home, `/services/` lists 4 services, `/projects/` 4 projects, contact page shows CF7 form, Settings → Nova saves and the footer bindings show values.
- Running the seed twice creates no duplicates.

## Deliver
Files changed, key decisions, any API you were unsure of (list exact function names so the lead can verify them first). Do not commit.
