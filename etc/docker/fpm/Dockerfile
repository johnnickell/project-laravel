FROM php:8.5.13-fpm-alpine

RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .pgsql-build-deps $PHPIZE_DEPS libpq-dev \
    && docker-php-ext-install pdo_pgsql pcntl \
    && apk del .pgsql-build-deps \
    && addgroup --gid 1000 --system systemuser \
    && adduser --uid 1000 --system --ingroup systemuser systemuser \
    && php -r 'exit(extension_loaded("pdo_sqlite") && extension_loaded("pdo_pgsql") ? 0 : 1);'

WORKDIR /app

COPY --chmod=755 etc/docker/fpm/entrypoint.sh /entrypoint.sh
COPY --chmod=644 etc/docker/fpm/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY --chmod=600 etc/docker/fpm/invitation-crontab /etc/fight-crontabs/systemuser

USER systemuser

EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
# With no explicit command the entrypoint owns FPM startup; do not inherit the base CMD.
CMD []
