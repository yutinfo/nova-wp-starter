# Task 15 — Finish task 14 (Codex ran out of quota) (agy)

Read `tasks/14-cache-seo-fixes.md` (full context) and `docs/DECISIONS.md`.
**Already done — do not touch:** `dropins/advanced-cache.php` (items 1, 5, 6, 7-store).
Your files: `wp-content/plugins/nova-core/src/PageCache.php`, `src/Seo.php`, `src/Seo/**`, `src/Shortcodes.php`, `src/Images.php`, `wp-content/themes/nova/inc/performance.php`. Nobody else is editing right now. No PHP on host — write carefully; the lead lints and tests.

Remaining items from task 14:
- **2** SEO: `Seo\Page::canonical()` / `page_url()` check `is_front_page()` before `is_singular()`; `Seo::canonical_override()` consistent. (Front end is already correct — do not change output for other pages.)
- **4** `PageCache.php` purge triggers: changes to post types `nova_testimonial` and `polylang_mo`; `edit_attachment`; `set_object_terms`; `added_post_meta` / `updated_post_meta` / `deleted_post_meta` when the key is in `\Nova\Core\Meta::ALLOWED_KEYS` or starts with `_nova_seo_`; `update_option_{nova_company|nova_seo|nova_privacy|nova_security}`. Keep the existing once-per-request debounce.
- **7** admin-bar "Purge page cache": must submit with POST (a small form in the toolbar node's HTML, or an admin-post handler that returns 405 for non-POST); nonce + `manage_options` stay.
- **8** `cli_install()`: confirm the temp file's `dirname()` equals `realpath( WP_CONTENT_DIR )`; `foreign_drop_in()` treats `is_link( $target )` as foreign.
- **9a** `Shortcodes::render_contact()`: when rendering the CF7 form call `wpcf7_enqueue_scripts()` if the function exists (CF7 CSS stays off — theme styles forms) so a form placed in a pattern/template still works; FormShield already hooks `wpcf7_enqueue_scripts`.
- **9b** `inc/performance.php`: the `wp_get_attachment_image_attributes` filter must not force `loading="lazy"` or remove `fetchpriority` for the LCP candidates: images with `fetchpriority="high"`, the single-post featured image (class `nova-feature-image` / `wp-post-image` on `is_singular()` main query), and the site logo.
- **9c** `Images.php` `refresh_converted_image()`: when a WebP sibling exists in attachment metadata, rewrite stale `.jpg/.png` candidates inside `srcset` too (do not bail out just because `srcset` exists).

Deliver: per item what changed; anything unsure. Do not commit.
