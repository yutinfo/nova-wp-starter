# Task 07 — Visual 2.0 fix round (Codex)

The lead rendered the site in real Chrome (light scheme forced) at 1440×900 and 390×844 and found the problems below. Attached screenshots: `tasks/shots-04/th/1440x900-00.jpg` (front page top), `tasks/shots-04/th/1440x900-04.jpg` (grey band at bottom), `tasks/shots-04/contact/390x844-02.jpg` (mobile header + form). Open them first.
Scope: theme files only (`style.css`, `assets/**`, `inc/**`, `functions.php`, `parts/**`, `templates/**`, `theme.json`). Do not touch `patterns/**` or `scripts/**`.
Keep everything that already works (counters, marquee, transit lines, dark mode, view transitions, bindings, `nova-i18n`, `nova-contact-link`, per-language empty `core/navigation`).

## 1. Front-page header invisible at top (root cause known)
On `body.home` the header is transparent with light text, but it is `position: sticky` in normal flow, so it sits **above** the hero on the light page background → white text on #F7F8FB, invisible (see 1440x900-00: top 40px).
Want: on the front page the header overlays the hero (`position: fixed` or the hero pulled up under it with a negative margin equal to header height, whichever keeps CLS 0), transparent with light text over the night hero; after 64px scroll it becomes the glass bar. The hero must keep its content clear of the header (add header height to hero top padding). Other pages unchanged (glass from start). Also remove any strip/gap above the header (seen at 800px width: a ~20px dark band above the bar).

## 2. Grey bands while scrolling (root cause known)
`nova-reveal` animates `opacity` on the element itself. Agy put `nova-reveal` on full-width sections that have a background (`has-background`, `nova-section-night`, `alignfull`). While such a section enters the viewport the whole section incl. its night background is semi-transparent → a grey band over white (1440x900-04 bottom, also CTA). 
Fix: an element with `nova-reveal` that has a background or is `alignfull` must never fade itself — apply the reveal to its direct children instead (same for `nova-stagger`). Also make the scroll-driven range finish early (`animation-range: entry 0% entry 60%` or similar) so content is fully opaque well before mid-screen, and the IntersectionObserver fallback must match.

## 3. TH/EN language switcher stacked vertically
Header shows a tall pill with "TH" in a white circle and "EN" under it (1440x900-00 and every page). Want: one horizontal segmented control, 32px tall, two segments "TH" | "EN", current segment filled, readable in BOTH header states (light text on transparent hero header, dark text on glass) and in dark mode. Polylang outputs `.pll-switcher.pll-layout-vertical > ul > li > a` — override its vertical layout with enough specificity. Keep links accessible (lang/hreflang stay, visible focus, `aria-current`).

## 4. Mobile header wraps to two rows and clips the site title (390×844)
At 390px "Nova Studio" sits at y≈0 half cut off, and the controls (menu, TH/EN, theme toggle, CTA) drop to a second row; header is ~78px. Want at < 782px: single row, 60–64px tall: site title left (fully visible), right side: TH/EN segmented (compact), theme toggle, menu button. Hide the CTA button below 480px (the contact link is in the menu). No wrapping at 360px.

## 5. Forms are unstyled (Contact Form 7 + comment form)
`contact/390x844-02.jpg`: inputs are thin default boxes, submit is a tiny grey "ส่งข้อความ / Send Message" that looks broken (CF7 disables it until the PDPA checkbox is ticked). Want consistent form styles for `.wpcf7-form` and `.comment-form` (and core search block input):
- labels 0.9375rem semibold above inputs, 8px gap; inputs/textarea/select 48px min height, radius 12px, 1px `outline` border, `base` bg, focus ring 3px primary at ~35% + border primary; works inside `nova-glass` panels and in dark mode.
- checkbox/acceptance: 20px custom box with visible focus, label text wraps nicely.
- submit = same look as `is-style-glow` primary button, full width on mobile; `:disabled` clearly disabled but still readable (≥ 3:1), cursor not-allowed.
- CF7 states: `.wpcf7-not-valid-tip` (error red with ≥4.5:1), `.wpcf7-response-output` success/error boxes, spinner aligned.
- comment form: same inputs; "Post Comment" uses the primary button style.

## 6. Bento second card has a big empty area
Services bento: item 2 (2×2) shows a small image + text and lots of empty space below (1440x900-01 in `tasks/shots-04/th/`). For the two big items make the featured image grow to fill the remaining card height (`object-fit: cover`, min-height) so cards look intentional.

## Verify
- `node wp-content/themes/nova/tools/validate-blocks.mjs` passes.
- `node --check` on changed JS.
- Report what you changed per item 1–6, and anything you could not verify (lead will re-screenshot).
Do not commit.
