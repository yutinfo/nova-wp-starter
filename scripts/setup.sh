#!/bin/sh
# Runs inside the wpcli container:  docker compose run --rm wpcli sh /scripts/setup.sh
# Idempotent and environment-aware (WP_ENV=local|staging|production). Safe to run again.
set -eu

# WP-CLI 3 runs `wp plugin` and `wp theme` as wp-admin (context "auto") and fires admin_init there.
# A plugin that sends the administrator to a welcome screen after activation (Polylang does, for
# 30 seconds) then ends every such command with exit code 0 and no output: on a new site the rest
# of the plugins, the theme and both cache drop-ins were silently skipped. The plain command-line
# context has no admin_init, so nothing can redirect.
wp() { command wp --context=cli "$@"; }

: "${WP_URL:?}" "${WP_ADMIN_USER:?}" "${WP_ADMIN_PASSWORD:?}" "${WP_ADMIN_EMAIL:?}"
ENV="${WP_ENV:-local}"

if [ "$ENV" = "production" ] && [ "$WP_ADMIN_USER" = "admin" ]; then
  echo "ERROR: choose a non-obvious WP_ADMIN_USER for production (not 'admin')." >&2
  exit 1
fi

echo "==> waiting for wp-config.php"
i=0
until [ -f /var/www/html/wp-config.php ]; do
  i=$((i+1)); [ "$i" -gt 60 ] && { echo "wp-config.php not found"; exit 1; }
  sleep 2
done

if ! wp core is-installed 2>/dev/null; then
  echo "==> installing WordPress"
  wp core install --url="$WP_URL" --title="Nova Studio" \
    --admin_user="$WP_ADMIN_USER" --admin_password="$WP_ADMIN_PASSWORD" \
    --admin_email="$WP_ADMIN_EMAIL" --skip-email
fi
echo "==> core $(wp core version) / env $ENV"

echo "==> languages"
wp language core install th --activate || true
wp site switch-language th || true

# Free plugins we keep. Everything else that nova-core replaces is retired below.
ACTIVE="polylang contact-form-7 flamingo redis-cache two-factor redirection \
duplicate-post safe-svg icon-block create-block-theme"
# Installed but off: need an account / production config.
INACTIVE="google-site-kit fluent-smtp wordfence"
# Replaced by nova-core modules (docs/DECISIONS.md D14) and the backup container (D16).
RETIRED="wp-super-cache ewww-image-optimizer limit-login-attempts-reloaded complianz-gdpr wordpress-seo simple-history \
updraftplus"

# Last release that still runs on the WordPress version of this image, for a plugin whose newest
# release needs a newer core (Flamingo's needs 7.2). Drop the entry when the image moves on.
fallback_version() {
  case "$1" in
    flamingo) echo "2.6.4" ;;
    *) echo "" ;;
  esac
}

echo "==> free plugins"
for p in $ACTIVE; do
  if wp plugin is-installed "$p"; then wp plugin activate "$p" || true
  elif ! wp plugin install "$p" --activate; then
    v="$(fallback_version "$p")"
    if [ -n "$v" ]; then
      echo "    $p: newest release refused, installing $v"
      wp plugin install "$p" --version="$v" --activate || echo "WARN: $p failed"
    else
      echo "WARN: $p failed"
    fi
  fi
done
for p in $INACTIVE; do
  wp plugin is-installed "$p" || wp plugin install "$p" || echo "WARN: $p failed"
done
for p in $RETIRED; do
  if wp plugin is-installed "$p"; then
    wp plugin deactivate "$p" 2>/dev/null || true
    wp plugin uninstall "$p" 2>/dev/null || wp plugin delete "$p" || true
  fi
done
if [ "$ENV" = "local" ]; then
  wp plugin is-installed query-monitor || wp plugin install query-monitor
  wp plugin activate query-monitor || true
else
  wp plugin deactivate query-monitor 2>/dev/null || true
fi
wp plugin delete hello akismet 2>/dev/null || true
wp language plugin install --all th 2>/dev/null || true

echo "==> site plugin + theme"
wp plugin activate nova-core
wp theme activate nova
for t in $(wp theme list --field=name --status=inactive); do wp theme delete "$t" || true; done

echo "==> caches"
# What happens when Redis is down is decided in our page-cache drop-in through a filter that Redis
# Object Cache has had since 3.1 (older versions used WP_REDIS_GRACEFUL, which 3.1 ignores).
case "$(wp plugin get redis-cache --field=version 2>/dev/null)" in
  [012].*|3.0|3.0.*) echo "    redis-cache: updating to 3.1 or newer"; wp plugin update redis-cache || echo "WARN: redis-cache not updated" ;;
esac
wp redis enable --force || true
wp redis update-dropin >/dev/null 2>&1 || true   # after a plugin update "enable" keeps the old drop-in
# Remove a foreign advanced-cache.php (e.g. left by WP Super Cache), then install ours.
if [ -f /var/www/html/wp-content/advanced-cache.php ] && ! grep -q "Nova page cache" /var/www/html/wp-content/advanced-cache.php; then
  rm -f /var/www/html/wp-content/advanced-cache.php
fi
rm -f /var/www/html/wp-content/wp-cache-config.php
rm -rf /var/www/html/wp-content/cache/supercache 2>/dev/null || true
wp nova cache install --force 2>/dev/null || echo "WARN: page cache drop-in not installed"

echo "==> settings"
wp rewrite structure '/%postname%/' --hard
wp option update timezone_string 'Asia/Bangkok'
wp option update default_comment_status closed
wp option update default_ping_status closed
wp option update users_can_register 0
wp option update default_role subscriber
# Polylang: language from the URL only (cache-safe, no browser redirect).
wp eval '$o = get_option("polylang"); if (is_array($o)) { $o["browser"] = 0; $o["force_lang"] = 1; $o["hide_default"] = 1; $o["redirect_lang"] = 1; update_option("polylang", $o); }'
if [ "$ENV" = "production" ]; then
  wp option update blog_public 1
else
  wp option update blog_public 0   # never index local/staging
fi

echo "==> translations"
for po in /var/www/html/wp-content/themes/nova/languages/*.po /var/www/html/wp-content/plugins/nova-core/languages/*.po; do
  # .mo for older tooling, .l10n.php for WordPress itself: a PHP array OPcache keeps in memory.
  [ -f "$po" ] && { wp i18n make-mo "$po"; wp i18n make-php "$po"; } || true
done

echo "==> admin: Nova colour scheme, plugin setup prompts"
# Existing users get the Nova scheme once; later runs leave each user's own choice alone.
wp eval 'if ( ! get_option( "nova_admin_scheme_applied" ) ) { foreach ( get_users( [ "fields" => "ID" ] ) as $id ) { if ( in_array( get_user_meta( $id, "admin_color", true ), [ "", "fresh", "modern" ], true ) ) { update_user_meta( $id, "admin_color", "nova" ); } } update_option( "nova_admin_scheme_applied", 1, false ); }'
# Redirection does nothing until its tables exist. No 404 log: every bot probe would cost a database write.
wp redirection database install >/dev/null 2>&1 || echo "WARN: Redirection tables not installed"
wp redirection setting expire_404 --set=-1 >/dev/null 2>&1 || true
wp redirection setting ip_logging --set=0 >/dev/null 2>&1 || true
# Setup and newsletter prompts of plugins this script has already configured.
wp eval '$d = (array) get_option( "pll_dismissed_notices", [] ); update_option( "pll_dismissed_notices", array_values( array_unique( array_merge( $d, [ "wizard", "review" ] ) ) ) );'
wp option update duplicate_post_show_notice 0 >/dev/null 2>&1 || true

echo "==> media: WebP sub-sizes for existing images"
wp nova images regenerate --yes 2>/dev/null || true

wp nova cache purge 2>/dev/null || true

echo "==> verify"
# A step above may fail softly (no network, a plugin gone from wordpress.org). Say so here instead
# of ending with "done" on a half-configured site.
missing=""
for p in $ACTIVE nova-core; do
  wp plugin is-active "$p" || missing="$missing plugin:$p"
done
[ "$(wp theme list --status=active --field=name)" = "nova" ] || missing="$missing theme:nova"
grep -q "Nova page cache" /var/www/html/wp-content/advanced-cache.php 2>/dev/null || missing="$missing page-cache-drop-in"
[ -f /var/www/html/wp-content/object-cache.php ] || missing="$missing object-cache-drop-in"
if [ -n "$missing" ]; then
  echo "ERROR: setup is incomplete:$missing" >&2
  echo "       Fix the cause shown above and run this script again (it is safe to repeat)." >&2
  exit 1
fi
echo "==> done. Seed demo content: docker compose run --rm wpcli wp eval-file /scripts/seed-content.php"
