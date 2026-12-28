# WP-CLI with the same Redis client and serializer as the web image, so the command line reads and
# writes the object cache exactly as the site does (cache purges, cron, option changes).
# Pinned: the floating "cli" tag moved from WP-CLI 2 to 3 under us and changed how plugin commands
# load WordPress (scripts/setup.sh explains what broke). Raise it on purpose, then run setup.sh on an
# empty site before trusting it.
FROM wordpress:cli-3.0.1-php8.3
USER root
RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS; \
    pecl install redis-6.2.0 igbinary-3.2.16; \
    docker-php-ext-enable redis igbinary; \
    apk del .build-deps; \
    rm -rf /tmp/pear; \
    php -r 'foreach ( [ "redis", "igbinary" ] as $e ) { extension_loaded( $e ) || exit( 1 ); }'
COPY --chmod=0755 cron.sh /usr/local/bin/nova-cron
USER www-data
