# WordPress 7.1.5 / PHP 8.4 / Apache, hardened + tuned for Nova.
FROM wordpress:7.1.5-php8.4-apache

# PHP extensions (pinned; change a version here, rebuild, run scripts/bench.sh):
#  - redis:    client for the page cache drop-in and Redis Object Cache
#  - igbinary: compact, faster serializer for the object cache (WP_REDIS_IGBINARY)
#  - brotli:   the page cache stores each page compressed once instead of Apache compressing every hit
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends $PHPIZE_DEPS; \
    pecl install redis-6.2.0 igbinary-3.2.16 brotli-0.21.1; \
    docker-php-ext-enable redis igbinary brotli; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /tmp/pear; \
    php -r 'foreach ( [ "redis", "igbinary", "brotli" ] as $e ) { extension_loaded( $e ) || exit( 1 ); }'

# Apache: compression, caching and security headers; hide version; no CGI.
# The base image enables remoteip.conf, which trusts X-Forwarded-For from every private range
# (any container or LAN peer could pick its own IP). We disable it; production mounts
# docker/wordpress/remoteip-production.conf, which trusts only the reverse proxy's address.
RUN set -eux; \
    a2enmod headers brotli deflate expires rewrite remoteip reqtimeout; \
    a2disconf serve-cgi-bin || true; \
    a2disconf remoteip || true

# Size of the worker pool (docker/wordpress/nova.conf). docker-compose.yml sets it next to the memory limit.
ENV NOVA_MAX_WORKERS=16

COPY nova.conf /etc/apache2/conf-available/zz-nova.conf
RUN a2enconf zz-nova && apache2ctl -t
