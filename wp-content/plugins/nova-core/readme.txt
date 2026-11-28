=== Nova Core ===
Contributors: novastudio
Tags: custom post types, block bindings, polylang, hardening, smtp
Requires at least: 7.0
Tested up to: 7.1.5
Requires PHP: 8.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Site functionality plugin for the Nova Studio bilingual WordPress website.

== Description ==

Nova Core provides the site-specific functionality for the Nova Studio block theme:

* Custom Post Types: `nova_service`, `nova_project`, and `nova_testimonial` plus the `nova_project_type` taxonomy.
* Registered post metadata exposed to the REST API and Block Editor.
* Block Bindings sources (`nova/meta` and `nova/company`).
* Company settings page under Settings -> Nova (`nova_company` option).
* Shortcodes `[nova_company key="..."]` and `[nova_contact]`.
* Polylang integration for custom post types, taxonomies, and company strings.
* Filterable security hardening and HTTP security headers.
* PHPMailer SMTP configuration via `SMTP_HOST` / `SMTP_PORT` constants.

== Installation ==

1. Place the `nova-core` folder in `wp-content/plugins/`.
2. Activate the plugin in WordPress Admin or via WP-CLI (`wp plugin activate nova-core`).
3. Configure company details under Settings -> Nova.

== Changelog ==

= 1.0.0 =
* Initial release.
