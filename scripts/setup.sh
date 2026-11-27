#!/bin/sh
# Runs inside the wpcli container:  docker compose run --rm wpcli sh /scripts/setup.sh
# Idempotent: safe to run again.
set -eu

: "${WP_URL:?}" "${WP_ADMIN_USER:?}" "${WP_ADMIN_PASSWORD:?}" "${WP_ADMIN_EMAIL:?}"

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

echo "==> core version: $(wp core version)"

echo "==> languages"
wp language core install th --activate || true
wp site switch-language th || true

echo "==> free plugins (active: work without any external account)"
ACTIVE="polylang wordpress-seo contact-form-7 flamingo redis-cache wp-super-cache ewww-image-optimizer \
limit-login-attempts-reloaded two-factor updraftplus redirection complianz-gdpr duplicate-post \
safe-svg icon-block simple-history create-block-theme query-monitor"
for p in $ACTIVE; do
  if wp plugin is-installed "$p"; then wp plugin activate "$p" || true
  else wp plugin install "$p" --activate || echo "WARN: $p failed"; fi
done

echo "==> free plugins (installed but inactive: need an account or production config)"
INACTIVE="google-site-kit fluent-smtp wordfence"
for p in $INACTIVE; do
  wp plugin is-installed "$p" || wp plugin install "$p" || echo "WARN: $p failed"
done
# Query Monitor is a dev tool: keep it off outside local.
[ "${WP_ENV:-local}" = "local" ] || wp plugin deactivate query-monitor || true
wp plugin delete hello akismet 2>/dev/null || true
wp language plugin install --all th || true

echo "==> site plugin + theme"
wp plugin activate nova-core
wp theme activate nova
for t in $(wp theme list --field=name --status=inactive); do wp theme delete "$t" || true; done

echo "==> object cache"
wp redis enable --force || true

echo "==> permalinks + basics"
wp rewrite structure '/%postname%/' --hard
wp option update timezone_string 'Asia/Bangkok'
wp option update blog_public 0   # local: discourage indexing

echo "==> compile translations"
for po in /var/www/html/wp-content/themes/nova/languages/*.po /var/www/html/wp-content/plugins/nova-core/languages/*.po; do
  [ -f "$po" ] && wp i18n make-mo "$po" || true
done

echo "==> done. Seed content with: docker compose run --rm wpcli wp eval-file /scripts/seed-content.php"
