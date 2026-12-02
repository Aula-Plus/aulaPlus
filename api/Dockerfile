# Pinned to an exact patch release so a cached base layer can't silently keep
# an older PHP: 8.3.36 fixes PHP2Shell (CVE-2026-109618, CVE-2026-109619).
FROM serversideup/php:8.3.36-fpm-nginx AS production

USER root

# pdo_pgsql/pgsql for Postgres, redis for cache/queue/session drivers.
RUN install-php-extensions pgsql pdo_pgsql redis

COPY docker/php/zz-security.ini /usr/local/etc/php/conf.d/zz-security.ini

WORKDIR /var/www/html

COPY --chown=www-data:www-data . .

RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --optimize-autoloader \
    && rm -rf /var/www/html/.git \
    && php artisan config:clear

USER www-data

# Starts php-fpm + nginx via the base image's s6 supervisor. AUTORUN keeps the
# Laravel caches (config/route/view/event) warm on boot but never migrates:
# web and worker containers start together and would race. Migrations run as a
# one-off ECS task in each deploy (.github/workflows/deploy.yml).
# Upload ceiling above the app's largest rule (materials: 20 MB), in both PHP
# and nginx. FPM children capped for the 1 GB task.
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=false \
    AUTORUN_LARAVEL_STORAGE_LINK=false \
    NGINX_CLIENT_MAX_BODY_SIZE=25M \
    PHP_FPM_PM_MAX_CHILDREN=10 \
    PHP_OPCACHE_ENABLE=1 \
    PHP_UPLOAD_MAX_FILE_SIZE=25M \
    PHP_POST_MAX_SIZE=25M \
    SSL_MODE=off

EXPOSE 8080
