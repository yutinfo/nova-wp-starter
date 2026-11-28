# Task 04 — Visual 2.0 design system, global effects, header/footer/templates (Codex)

Read `docs/VISUAL.md` (the contract — follow it exactly) and `AGENTS.md`. The current theme works; you are upgrading it.
Another agent is rewriting `patterns/*.php` and `scripts/seed-content.php` in parallel using the class names from VISUAL.md — **do not touch those files**. Ignore errors coming from them.

## Scope (files you may change)
`wp-content/themes/nova/`: `theme.json`, `styles/*.json`, `style.css` (you may split into `assets/css/*.css` and enqueue), `functions.php` (you may split into `inc/*.php`), `parts/*.html`, `templates/*.html`, `assets/js/**` (new), `assets/img/**` (new SVGs), `languages/th.po` (add your new strings), `readme.txt`, `tools/validate-blocks.mjs`.
Font `assets/fonts/sora-latin-wght-normal.woff2` is provided — register it in theme.json (`fontFace` with `fontWeight: "100 800"`). Do not delete existing fonts.

## Build
1. **Tokens** in theme.json per VISUAL.md: palette (old slugs new values + `night`, `night-2`, `glow`), fonts (`sora`, `plex-thai`), font sizes incl. `display`, spacing, shadows (2, used sparingly), `custom` values for easing/durations/radius. Element + block styles updated (headings Sora, buttons, links, navigation, details, quote, separator). Keep `appearanceTools`, `useRootPaddingAwareAlignments`.
2. **Block styles** `is-style-glow`, `is-style-ghost-light` for core/button (register in PHP + CSS).
3. **CSS for every class in the VISUAL.md component table**, organised with `@layer` (tokens, base, layout, components, utilities), mobile-first, logical properties, `:focus-visible` on every interactive element, `@media (hover:hover)` guards, full `prefers-reduced-motion` handling. Use `@supports (animation-timeline: view())` for scroll-driven reveals with a JS fallback.
4. **Transit lines (signature)**: server-side `render_block` filter injects, as the first child of any group with class `nova-hero`, a decorative inline SVG (`aria-hidden="true"`, `focusable="false"`): 3–4 smooth curved route lines across the area (colors `glow` at low opacity, `primary`, `accent`), 5–7 station dots, and light pulses travelling along the lines using `stroke-dasharray`/`stroke-dashoffset` animation with staggered delays. Add a soft radial glow behind the content and a top-to-bottom fade mask. Must not cause overflow or CLS; must look good at 360px and 1920px. `nova-hero--short` variant (46svh) for archive title bands. Pure CSS animation, paused for reduced motion.
5. **JS (view script modules, WordPress Interactivity API where state is involved)** — register with `wp_register_script_module` / `wp_enqueue_script_module`, load only when needed (e.g. enqueue counter module only if the page content contains `nova-counter`, via `render_block` detection):
   - `nova/theme` store: dark-mode toggle button in header (`data-wp-interactive`, `aria-pressed`, localStorage). Inline head script (via `wp_head` priority 0, tiny, no external file) applies saved theme before paint.
   - counters (`nova-counter`): count up once when 40% visible, ~1.2s ease-out, keep prefix/suffix, respect reduced motion.
   - reveal fallback (IntersectionObserver) only when `animation-timeline` unsupported.
   - spotlight pointer tracking (`--mx`, `--my`) with rAF throttling, pointer-fine devices only.
   - marquee: duplicate children once for seamless loop (`aria-hidden` on clones, `inert`), pause on hover/focus-within.
   - header state after scroll (fallback when scroll-driven animation unsupported).
   Total ≤ 15 KB unminified. No libraries, no jQuery, every listener cleanable, guard every query.
6. **View transitions**: `@view-transition { navigation: auto; }`; `view-transition-name: nova-header` on header; filter `render_block_core/post-featured-image` to add `style="view-transition-name: nova-media-{postId}"` (unique per page — only on the single template and on archive cards, never twice on the same page).
7. **Header** (`parts/header.html`): per VISUAL.md — overlay on front page (detect with body class `home`), glass after scroll, nav, TH/EN switcher (keep `nova-language-switcher` group + Polylang block), dark-mode toggle (render it from a small dynamic pattern or `render_block` hook so it can use Interactivity directives and translated aria-label), CTA button `nova-i18n nova-contact-link` (keep both classes — existing PHP relies on them). Mobile overlay menu styled full-screen night, big links, staggered in.
8. **Footer** (`parts/footer.html`): night background, keep existing bindings / `nova-i18n` headings / empty `core/navigation` (it is filled per language by the plugin — keep it without `ref` and without inner blocks), add `nova-wordmark` paragraph at the bottom.
9. **Templates**: `front-page.html` keeps header + full-width post-content + footer (content comes from the page). `single.html`: reading progress bar, big featured image, 68ch body, author/date row, related posts (3, same category) at bottom. Archives (`archive`, `home`, `archive-nova_service`, `archive-nova_project`, `taxonomy-nova_project_type`, `search`): `nova-hero nova-hero--short` title band + bento (services) / media-zoom (projects, posts) cards. `single-nova_service`, `single-nova_project`, `page.html`, `404.html` upgraded to match. Keep block bindings already used.
10. Update `tools/validate-blocks.mjs` if needed and keep it passing. Add any new strings to `languages/th.po` (natural Thai).

## Quality bar
Look of Linear/Vercel/Stripe marketing pages: generous whitespace, strong type hierarchy, few but precise effects, perfect alignment on an 8px rhythm, hairline borders instead of heavy shadows, one dramatic night section between calm light sections. Check every color pair for contrast (≥ 4.5:1 text). No horizontal overflow at 360px.

## Verify before you report
- `node wp-content/themes/nova/tools/validate-blocks.mjs` passes; theme.json/styles parse.
- You cannot run PHP or a browser here; say exactly what you could not verify. The lead will lint in Docker and review screenshots at 1440/1024/390px.

## Deliver
Files changed, the class list implemented (tick against VISUAL.md table), JS size total, anything not done. Do not commit.
