# Nova admin UI — design contract

The WordPress admin of a Nova site should look like it belongs to the site, without moving
anything a WordPress user already knows. This file is the contract for that work
(module `admin-skin`, class `Nova\Core\Admin\Skin`).

## 1. Principles

1. **Recognition before novelty.** Menu order, menu names, icons, list tables, screen options,
   the block editor and every core URL stay exactly where WordPress puts them. A person who
   learned WordPress elsewhere must be able to work here without being told anything.
2. **Different by colour, type and tidiness, not by layout.** Nova changes the palette, the
   typeface for Thai/Latin UI text, the sign-in page and the dashboard's first screen.
   It does not change sizes, spacing or positions of core controls.
3. **Never hide what core shows.** No `display: none` on core elements, no removed menus, no
   suppressed error or warning notices. Noise is removed at the source (a widget is unregistered,
   a plugin's promotion is switched off by its own setting), not painted over.
4. **Always reversible by the user.** "Nova" is an ordinary admin colour scheme: Users → Profile →
   Admin Color Scheme lets anyone pick another one, and the global styling goes with it.
   `add_filter( 'nova_core_module_admin-skin', '__return_false' );` switches the whole module off.
5. **Accessible by default.** Text contrast at least 4.5:1, UI boundaries at least 3:1, a visible
   2px focus ring on every interactive element, state never shown by colour alone, and no motion
   when `prefers-reduced-motion: reduce` is set.

## 2. Palette (same tokens as the front end, `docs/VISUAL.md`)

| Token | Hex | Use in admin |
|---|---|---|
| ink | `#0A1024` | admin menu and toolbar background, headings |
| night | `#060A18` | submenu background, deepest surfaces |
| ink-3 | `#16204A` | hover / raised surface on dark |
| primary | `#2F5BFF` | current menu item, primary buttons, links, focus ring |
| primary-dark | `#1F3FD6` | hover / active of primary |
| primary-mid | `#2850EB` | intermediate shade of primary |
| primary-light | `#5F82FF` | lighter primary (hover on dark) |
| glow | `#9DB6FF` | highlighted text on dark (submenu hover / focus) |
| accent | `#FFB224` | count bubbles, current-item marker, staging badge — always with ink text |
| canvas | `#F7F8FB` | page background of Nova screens and sign-in page, table header rows |
| canvas-2 | `#EEF1F7` | light text on dark |
| line | `#DCE2EE` | card and field borders |
| ink-2 | `#4A5570` | secondary text on light |
| icon | `#A9B4D0` | menu icons on dark |
| muted-dark | `#8792B0` | muted text on dark |

State colours (success / warning / error) stay WordPress's own.

## 3. Colour scheme: mapping from core's "Modern"

`assets/admin/scheme.css` is derived from WordPress 7.1.5 `wp-admin/css/colors/modern/colors.css`
(reference copy for the worker: `tasks/ref-wp-admin/colors-modern-colors.css`). Selectors are kept
as they are; only colours change:

| In Modern | Meaning | Nova |
|---|---|---|
| `#1e1e1e` | menu / toolbar background | `#0A1024` |
| `rgb(12.15, 12.15, 12.15)` | submenu, darker background | `#060A18` |
| `rgb(47.85, 47.85, 47.85)` | lighter dark surface | `#16204A` |
| `#3858e9` | highlight | `#2F5BFF` |
| `rgb(33.04, 68.73, 230.46)`, `rgb(50.4, 79.2, 209.7)` | highlight, slightly darker | `#2850EB` |
| `rgb(23.69, 58.15, 214.31)` | highlight, darkest | `#1F3FD6` |
| `rgb(101.92, 126.54, 238.08)` | highlight, lighter | `#5F82FF` |
| `#7b90ff` | highlighted text on dark | `#9DB6FF` |
| `#f0f0f0` | light text on dark | `#EEF1F7` |
| `rgb(187.5, 187.5, 187.5)` | menu icon | `#A9B4D0` |
| `#949494` | muted text on dark | `#8792B0` |
| `#fff`, `#ffffff`, `#dddddd`, `#fbfbfc`, reds | unchanged | unchanged |

The `--wp-admin-theme-color*` custom properties (and their `--rgb` variants) follow the same
mapping, so the block editor and component library pick up the Nova primary.

Additions on top of the mapping, in the same file:
- count bubbles (`.update-plugins`, `.awaiting-mod`, `.menu-counter`, toolbar update count):
  background `#FFB224`, text `#0A1024`;
- current top-level menu item: an inset 3px `#FFB224` bar on the inline-start edge.

The file starts with a comment naming its source file and WordPress version, so it can be
re-derived when core changes the Modern scheme.

## 4. Typography

UI text uses **IBM Plex Sans Thai** (400, 600) when the Nova scheme is active and the active theme
is `nova` (the font files are the theme's, `wp-content/themes/nova/assets/fonts/`); otherwise the
system font stack of core stays. `font-display: swap`, same `unicode-range` split (Thai / Latin)
as the theme uses.

Never set `font-family` on anything that can be an icon (`.dashicons`, `.ab-icon`,
`.wp-menu-image`, `::before` of those), on code (`code`, `pre`, `kbd`, `.CodeMirror`,
`textarea.code`) or inside the editor canvas (`.editor-styles-wrapper`). Font sizes and line
heights of core stay as they are.

## 5. What changes, screen by screen

| Screen | Change | Stays |
|---|---|---|
| Every admin screen (Nova scheme) | palette, UI font, 6px radius on buttons and fields, 8px on boxes, table header row `#F7F8FB`, focus ring | every position, size, label, icon |
| Toolbar | environment badge next to the site name when the site is not production (`LOCAL`, `DEVELOPMENT`, `STAGING`), also on the front end; from 783px up only (on a phone the toolbar is full and its last item would wrap) | all core toolbar items |
| Sign-in page | brand colours, site icon or site name in place of the WordPress logo, logo links to the site | fields, order, language switcher, lost-password and back-to-site links |
| Dashboard | "Nova" widget first: site status for administrators, quick actions for everyone; WordPress news widget, welcome panel and the Redis metrics widget are not registered | At a Glance, Activity, Site Health, Quick Draft |
| Nova screens | one shared stylesheet: page header with a one-line description, cards, status pills with icon + text, settings tables inside a white card | what each screen shows and where its controls are |
| Footer | "Nova · {site name}" on the left | WordPress version on the right |

## 6. Files

```
src/Admin/Skin.php            scheme registration, defaults, sign-in page, dashboard, badge, footer
assets/admin/scheme.css       the colour scheme (section 3)
assets/admin/skin.css         global polish, every rule under body.nova-skin
assets/admin/screens.css      Nova screens + dashboard widget (loaded whatever the scheme)
assets/admin/login.css        sign-in page
```

## 7. Rules found while testing (keep them)

- **Never write the class selector of the editor canvas** (`.editor-styles-wrapper`, `.wp-block…`) in an admin stylesheet. The block editor copies every stylesheet that contains one into its iframe and logs "was added to the iframe incorrectly". To exclude the canvas, match it with `[class~="editor-styles-wrapper"]`.
- **Existing users keep their scheme.** New users get Nova (`insert_user_meta`); `scripts/setup.sh` switches users who are still on a WordPress default once (flag `nova_admin_scheme_applied`). Anyone can go back under Profile → Administration Color Scheme. With the module off (`nova_core_module_admin-skin`), WordPress falls back to its default scheme by itself.
- **Plugin prompts are closed through the plugin's own setting**, never hidden with CSS: Polylang wizard/review (`pll_dismissed_notices`), Duplicate Post newsletter (`duplicate_post_show_notice`), Redirection (its tables are installed, which is what the prompt asks for). Core notices (updates, errors) are never touched.
- Checked at 1440×900 and 390×844: Dashboard, Posts, Add post, Plugins, Profile, Nova → Overview, sign-in page; no horizontal scroll at 390px.
