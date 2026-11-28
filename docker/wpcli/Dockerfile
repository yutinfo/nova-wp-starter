# WP-CLI with phpredis so cache purges/preloads work from the command line too.
FROM wordpress:cli
USER root
RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS; \
    pecl install redis-6.2.0; \
    docker-php-ext-enable redis; \
    apk del .build-deps; \
    rm -rf /tmp/pear
USER www-data
