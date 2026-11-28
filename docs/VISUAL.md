# Nova Visual 2.0 — contract

Goal: the site must look and feel like a hand-built React/Next.js marketing site (Linear / Vercel / Stripe tier) while staying a normal, editable WordPress block theme. No React, no build step, no page builder. JS only where CSS cannot do it.
This file extends `docs/DESIGN.md`. Where they disagree on visuals, **this file wins**.

## Direction
"Bangkok after dark, on rails." A digital studio that moves clients from idea to launch like a skytrain line: precise route lines, glowing station dots, city night in deep navy with Chao Phraya sunset amber as the single warm accent. Light sections are crisp cool white; dark "night" sections carry the drama.

**Signature element — Transit lines:** thin curved route lines (2px) drawn in SVG, with small light pulses travelling along them (stroke-dash animation). Used: (1) hero background, (2) the process "route" component, (3) station dots as list bullets / eyebrow dot. Nowhere else — keep the rest quiet.

**Forbidden:** gradient text, purple/indigo gradients, emoji icons, identical icon-title-blurb card triplets, the same shadow on everything, centered-everything layouts, parallax that moves text, autoplay video.

## Tokens (theme.json palette — keep old slugs, new values; add 3 slugs)
| slug | hex | use |
|---|---|---|
| base | #F7F8FB | page bg |
| base-2 | #EEF1F7 | alt section |
| contrast | #0A1024 | text |
| contrast-2 | #4A5570 | muted text |
| primary | #2F5BFF | links, primary button |
| primary-dark | #1F3FD6 | hover |
| accent | #FFB224 | the warm accent (marks, pulses, badges) — never body text on light bg |
| outline | #DCE2EE | hairlines |
| **night** | #060A18 | dark sections, hero, footer |
| **night-2** | #0E1530 | surfaces on night |
| **glow** | #9DB6FF | text/lines on night |

Text on night: #E8EDFF (use `base` at 92% via CSS) and `glow` for muted.

## Type
- Display/headings: **Sora** variable (`assets/fonts/sora-latin-wght-normal.woff2`, weights 100–800, slug `sora`), Thai glyphs fall back to IBM Plex Sans Thai: `font-family: Sora, "IBM Plex Sans Thai", sans-serif`.
- Body: IBM Plex Sans Thai (slug `plex-thai`), 400/600.
- Scale (fluid, clamp with rem term): body 1.0625rem; h3 1.375→1.75rem; h2 2→3.25rem; h1 2.5→4.5rem; **display** 2.75→6rem (font-size slug `display`).
- Headings weight 650, letter-spacing −0.02em (Latin). Thai heading line-height ≥ 1.3, body 1.75.

## Motion
- Easing `--nova-ease: cubic-bezier(.2,.7,.2,1)`; durations 180ms (ui), 450ms (reveal), 800ms (hero).
- Animate only transform/opacity (and stroke-dashoffset in SVG). Everything respects `prefers-reduced-motion: reduce` (reveals show instantly, marquees become horizontally scrollable lists, pulses stop).
- Cross-document **View Transitions**: `@view-transition { navigation: auto; }`; header keeps `view-transition-name: nova-header`; featured images morph between archive card and single page (`view-transition-name: nova-media-<postId>` set server-side).
- Core speculative loading (prefetch) stays on → instant navigation, SPA feel.

## Component classes (CSS/JS by Codex in task 04 — used in markup by agy in task 05)
Use these exact class names (add via block `className`). Block styles marked *(style)* are registered with `register_block_style`.

| class / style | applies to | behaviour |
|---|---|---|
| `nova-hero` | full-width group (night bg) | min-height 92svh, content vertically centered, server injects the animated transit-lines SVG as first child (`aria-hidden`) |
| `nova-eyebrow` | paragraph | pill label, small caps-ish, leading pulsing station dot (accent) |
| `nova-display` | heading | uses `display` size, tight tracking |
| `nova-accent-text` | `<mark>` inside heading (rich text highlight) | no bg; hand-drawn amber underline swash (SVG mask), text keeps heading colour |
| `nova-lead` | paragraph | 1.25rem, muted, max 60ch |
| `is-style-glow` *(style)* | core/button | primary bg, soft blue glow on hover, arrow icon slides 4px |
| `is-style-ghost-light` *(style)* | core/button | transparent, 1px glow border, for night sections |
| `nova-reveal` | any block | fade-up 24px when entering viewport (CSS `animation-timeline: view()` with IntersectionObserver fallback) |
| `nova-stagger` | parent | its direct children reveal one after another (60ms) |
| `nova-glass` | group | translucent surface + backdrop blur, hairline border |
| `nova-frame` | image | rounded 20px, hairline border, subtle perspective tilt on desktop, floating chip slot |
| `nova-float-chip` | group inside a group with `nova-frame` | absolutely positioned glass chip (e.g. "+42% conversion"), gentle float animation |
| `nova-marquee` | core/query **or** group | its post-template / children scroll horizontally forever, duplicated by JS for seamless loop, pauses on hover/focus, edge fade mask |
| `nova-bento` | core/query | post-template becomes a 6-col bento grid: item 1 spans 4×2, item 2 spans 2×2, items 3+ span 3 — collapses to 1 col on mobile |
| `nova-spotlight` | group (card) | radial glow follows the pointer (`--mx/--my` set by JS), border lights up |
| `nova-media-zoom` | group (card) containing featured image | image scales 1.04 on hover, overlay gradient for text |
| `nova-counter` | paragraph whose text starts with a number, e.g. `120+`, `98%`, `7 ปี` | counts up from 0 when visible (Interactivity API), keeps suffix; final value is in HTML (no-JS safe) |
| `nova-route` | group containing groups `nova-route__stop` | process steps on a transit line: horizontal on desktop with station dots + travelling pulse, vertical on mobile |
| `nova-route__stop` | group | one station: number badge, title, text |
| `nova-section-night` | full-width group | night bg, light text, links glow, subtle noise texture + top hairline gradient |
| `nova-cta-ring` | group | big CTA panel with animated conic-gradient border (`@property` angle) |
| `nova-split` | columns | asymmetric 5/7 heading-left layout used for section intros |
| `nova-wordmark` | paragraph (footer) | giant outlined "Nova Studio" text, clipped at bottom |

## Header / footer / templates (Codex)
- Header: sticky; on the front page it overlays the hero (light text, transparent) and turns into a glass bar after 64px scroll (scroll-driven animation, JS fallback). Other pages: glass bar from the start. Includes the TH/EN switcher and a **dark-mode toggle** (sun/moon inline SVG, `aria-pressed`, Interactivity API store `nova/theme`, saved in localStorage, no flash — tiny inline script in `<head>` sets `data-theme` before paint). Mobile: full-screen night overlay menu with large links, staggered entrance.
- Dark mode = same tokens remapped under `[data-theme="dark"]` (and `prefers-color-scheme` when no choice saved). `styles/dark.json` stays as the Site Editor variation.
- Footer: night, 4 columns as now + bottom `nova-wordmark`.
- Single post: reading progress bar (CSS scroll-driven), large featured image with view-transition name, max 68ch body.
- Archives (services/projects/blog): page title band in night with transit lines (reuse `nova-hero` at 46svh via class `nova-hero nova-hero--short`), bento/media-zoom cards.

## Budgets (lead will measure)
- Theme JS total ≤ 15 KB unminified (view modules), CSS ≤ 45 KB. No libraries.
- LCP: hero image `fetchpriority="high"`, not lazy. CLS < 0.05. No horizontal overflow at 360px.
- Lighthouse mobile: Performance ≥ 90, Accessibility ≥ 95. All text ≥ 4.5:1 (large ≥ 3:1), focus visible everywhere.

## Images (Codex, task 06)
`content/images/hero-night.jpg` (16:10) and `content/images/studio-night.jpg` (16:9) — see task 06.
