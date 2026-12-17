# PHP CLI with everything the package and its test suite need:
# phpredis (and predis via Composer), pcntl/posix for queue workers and the chaos test.
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli-alpine

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN install-php-extensions redis pcntl \
    && apk add --no-cache git unzip su-exec

ENV HOME=/tmp \
    COMPOSER_HOME=/tmp/composer

COPY entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint \
    && mkdir -p /app/vendor /tmp/composer/cache

WORKDIR /app

ENTRYPOINT ["entrypoint"]
CMD ["composer", "test"]
