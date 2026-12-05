#!/bin/sh
# Runs inside the wpcli container:  docker compose run --rm wpcli sh /scripts/setup.sh
# Idempotent and environment-aware (WP_ENV=local|staging|production). Safe to run again.
set -eu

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

echo "==> free plugins"
for p in $ACTIVE; do
  if wp plugin is-installed "$p"; then wp plugin activate "$p" || true
  else wp plugin install "$p" --activate || echo "WARN: $p failed"; fi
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
wp redis enable --force || true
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
  [ -f "$po" ] && wp i18n make-mo "$po" || true
done

echo "==> media: WebP sub-sizes for existing images"
wp nova images regenerate --yes 2>/dev/null || true

wp nova cache purge 2>/dev/null || true
echo "==> done. Seed demo content: docker compose run --rm wpcli wp eval-file /scripts/seed-content.php"
