# Task 23 — Nova admin skin (module `admin-skin`)

Read `AGENTS.md`, then **`docs/ADMIN-UI.md`** — it is the design contract (principles, palette,
colour mapping, what may and may not change). This sheet adds scope and acceptance.
Other workers are editing other files of this plugin in parallel; ignore problems outside your
files and report them.

## Goal

The WordPress admin looks like part of the Nova site (navy menu, Nova blue, amber markers, Thai UI
font, branded sign-in page, a useful first dashboard screen) while every core control stays where a
WordPress user expects it. A user who prefers stock WordPress picks another colour scheme in their
profile and gets it back.

## Files

May create / edit:
- `wp-content/plugins/nova-core/src/Admin/Skin.php` (new)
- `wp-content/plugins/nova-core/assets/admin/scheme.css`, `skin.css`, `screens.css`, `login.css` (new)
- `wp-content/plugins/nova-core/src/Admin/Overview.php`
- `wp-content/plugins/nova-core/src/Admin/Menu.php` (only if a shared page-header helper is needed)

Read only: everything else. In particular do not edit `src/Plugin.php` (the lead has already added
`'admin-skin' => Admin\Skin::class` to the module list), other modules' PHP, the theme, or
`languages/*`. Reference material (not shipped, git-ignored): `tasks/ref-wp-admin/` holds core's
`colors-modern-colors.css`, the scheme SCSS sources and `login.css` from WordPress 7.1.5.

## What to build

### 1. `Nova\Core\Admin\Skin` (`final`, `register(): void`, `declare(strict_types=1)`)

a. **Colour scheme.** On `admin_init` (early) register
   `wp_admin_css_color( 'nova', 'Nova', <url of assets/admin/scheme.css with filemtime version>, [ '#0A1024', '#060A18', '#2F5BFF', '#FFB224' ], [ 'base' => '#A9B4D0', 'focus' => '#FFFFFF', 'current' => '#FFFFFF' ] )`.
b. **Default for new users only.** Filter `insert_user_meta` (`$meta, $user, $update, $userdata`):
   when `! $update` and `$userdata['admin_color']` is empty, set `$meta['admin_color'] = 'nova'`.
   Never change the scheme of an existing user (the lead switches existing users in `scripts/setup.sh`).
c. **`nova-skin` body class** (`admin_body_class`) and **`skin.css`** (`admin_enqueue_scripts`)
   only when the current user's `admin_color` is `nova`. `screens.css` is enqueued on Nova screens
   and on the Dashboard whatever the scheme. Find the Nova screens from `Menu.php` (top-level slug
   and how subpages are added) — do not guess hook suffixes; match them the way Menu.php defines them.
d. **Font.** When the scheme is `nova` and `get_template() === 'nova'`, print `@font-face` rules for
   IBM Plex Sans Thai 400 and 600 (Thai + Latin files in the theme's `assets/fonts/`; copy the
   `unicode-range` values the theme itself uses — find them with a search in
   `wp-content/themes/nova/`) via `wp_add_inline_style`, and set a CSS custom property that
   `skin.css` uses, falling back to core's system stack. Icon, code and editor-canvas rules: see
   contract §4.
e. **Sign-in page.** `login_enqueue_scripts` → `login.css` + one inline rule carrying the logo URL
   (`get_site_icon_url( 168 )`); when the site has no icon, show the site name as a text wordmark
   instead of an image (no WordPress logo). `login_headerurl` → `home_url( '/' )`,
   `login_headertext` → site name. Keep every core element and its order.
f. **Dashboard.** On `wp_dashboard_setup`: `remove_meta_box( 'dashboard_primary', 'dashboard', 'side' )`,
   `remove_meta_box( 'dashboard_rediscache', 'dashboard', 'normal' )`,
   `remove_action( 'welcome_panel', 'wp_welcome_panel' )`; add widget `nova_overview` titled "Nova",
   first in the main column. Content:
   - *Site status* (only for `manage_options`): the same facts the Nova Overview screen shows
     (cache, backups, security, …). Refactor `Overview.php` so both places render from one
     source of data (for example a public method returning a list of
     `[ 'label' => string, 'state' => 'ok'|'warn'|'bad', 'text' => string, 'url' => string ]`).
     Do not compute anything twice per request and do not add remote calls.
   - *Quick actions* (each only if the user has the capability): New post, New page, New project /
     service when those post types exist (`post_type_exists`), Media library, Company info, View site.
   Keep At a Glance, Activity, Site Health and Quick Draft.
g. **Environment badge.** `admin_bar_menu`: a node right after the site name when
   `wp_get_environment_type() !== 'production'` and the user can `edit_posts`; text `LOCAL`,
   `DEVELOPMENT` or `STAGING`; its `title` says "This is the {type} site, not the live one."
   It must also show on the front end when the toolbar is visible, so its few CSS rules go inline
   with the `admin-bar` style handle. Staging: `#FFB224` on `#0A1024`; local / development:
   `#9DB6FF` on `#0A1024`.
h. **Footer.** `admin_footer_text` → "Nova · {site name}" ("Nova" links to the Nova Overview screen
   for users with `manage_options`). Leave the version text on the right alone.

### 2. `assets/admin/scheme.css`
Start from a copy of `tasks/ref-wp-admin/colors-modern-colors.css`, apply the mapping table of
contract §3 to every colour value (including the `rgb(...)` forms and the
`--wp-admin-theme-color*` variables with their `--rgb` triplets), then append the two additions
(amber count bubbles, amber current-item bar). Keep every selector. After editing, search the file:
none of `#1e1e1e`, `#3858e9`, `#7b90ff`, `12.15`, `47.85`, `187.5`, `#949494` may remain.

### 3. `assets/admin/skin.css` (every rule starts with `body.nova-skin`)
Only what contract §5 "Every admin screen" lists. No changes to width, height, padding, margin or
position of core controls. `@media (prefers-reduced-motion: reduce)` removes transitions you add.

### 4. `assets/admin/screens.css`
Styles for Nova screens and the dashboard widget: page header (title + one-line description),
`.nova-cards` grid (auto-fit, min 260px), `.nova-card`, `.nova-status` with modifiers `--ok`,
`--warn`, `--bad` (each has an icon or text label besides its colour), `.form-table` and
`.widefat` inside white cards with 8px radius and `#DCE2EE` border, content max-width 1200px.
Move the inline `<style>` block of `Overview.php` into this file and delete it there.
The other Nova screens (Security, Speed & cache, Privacy, SEO, Activity, Backups, Company info) are
rendered by other modules that you must not edit: style them through the shared body classes and
the standard WordPress markup they already use (`.wrap`, `h1`, `h2`, `.form-table`, `.widefat`,
`.notice`, `.submit`), so they improve without any PHP change.

### 5. `assets/admin/login.css`
Canvas `#F7F8FB`; the form is a white card (12px radius, 1px `#DCE2EE`, soft shadow); primary button
`#2F5BFF` (hover `#1F3FD6`); links `#2F5BFF`; 2px focus ring; error / message boxes keep core's
colours by type. Works at 320px width. No background images.

## Rules
- No JavaScript. No external resources. No `display: none` on core elements. `!important` only
  where core's own rule uses it (comment each one).
- Use logical properties (`border-inline-start`, `margin-inline`, …) for anything directional.
- Every string translatable (`'nova-core'`), English source text; escape all output; capability
  checks as above; asset versions from `filemtime`.
- Contrast: check each text/background pair you introduce against 4.5:1 and list the pairs in your
  report.

## Acceptance (the lead checks in a browser at 1440×900 and 390×844)
1. Scheme "Nova": menu and toolbar navy, primary buttons and links `#2F5BFF`, count bubbles amber,
   no leftover Modern blue on Dashboard, Posts, Edit post, Plugins, Users, Profile, Nova Overview.
2. Profile → another scheme: stock look returns (dashboard widgets, badge and Nova screen layout stay).
3. Sign-in page shows the site identity, all core controls, visible focus, and fits 390px.
4. Tab through Dashboard and a Nova screen: order unchanged from core, focus always visible.
5. `add_filter( 'nova_core_module_admin-skin', '__return_false' )` → stock WordPress admin.
6. `php -l` clean (lead runs it), no PHP notices on Dashboard, Profile, sign-in, Nova Overview.

## Deliver
Files changed and why; the contrast pairs; anything you could not verify (you cannot run PHP or a
browser here — say so, do not claim it works). Do not commit.
