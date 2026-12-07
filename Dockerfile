# Navesta API — production image: Laravel Octane on FrankenPHP (PHP 8.4).
# Octane keeps the app booted between requests (several times the throughput
# of a classic PHP server). The same image runs the web API, the queue
# workers and the scheduler; docker-compose.yml picks the role with `command`.
# PHP 8.4 to match composer.json's platform (8.4.6): the locked Symfony 8.1
# packages need >= 8.4.1, so an 8.3 image fails at `composer install`.
FROM dunglas/frankenphp:1-php8.4

# PHP extensions + PostgreSQL 17 client tools (pg_dump / psql, used by backups)
RUN set -eux; \
    install-php-extensions pdo_pgsql intl zip bcmath pcntl opcache; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates curl gnupg unzip; \
    install -d /usr/share/postgresql-common/pgdg; \
    curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc; \
    . /etc/os-release; \
    echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends postgresql-client-17; \
    apt-get purge -y --auto-remove gnupg; \
    rm -rf /var/lib/apt/lists/*; \
    # The base image gives frankenphp a file capability (bind ports 80/443 without root).
    # Hosts that run containers with no-new-privileges (e.g. Render) refuse to execute
    # such binaries: "Operation not permitted". We listen on 8000/$PORT, so drop it;
    # a plain copy doesn't carry the capability over.
    cp /usr/local/bin/frankenphp /tmp/frankenphp; \
    mv -f /tmp/frankenphp /usr/local/bin/frankenphp; \
    chmod 755 /usr/local/bin/frankenphp

# PHP: production defaults, plus upload limits for statements (10 MB) and OPcache
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/navesta.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first so code changes don't invalidate this layer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
# Also writes into public/ here (the blog images link and Octane's FrankenPHP worker
# script): at runtime the app user can't write to public/
RUN set -eux; \
    composer dump-autoload --optimize --classmap-authoritative --no-dev; \
    php artisan package:discover --ansi; \
    php artisan filament:assets; \
    mkdir -p storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    ln -sfn /app/storage/app/public public/storage; \
    cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php; \
    useradd --system --uid 1000 --home /app navesta; \
    chown -R navesta:navesta storage bootstrap/cache /data /config

COPY docker/entrypoint.sh /usr/local/bin/navesta-entrypoint
RUN chmod +x /usr/local/bin/navesta-entrypoint

# Run as an unprivileged user; port 8000 needs no root
USER navesta
ENV OCTANE_SERVER=frankenphp
EXPOSE 8000
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s CMD curl -fsS "http://localhost:${PORT:-8000}/health" > /dev/null || exit 1

ENTRYPOINT ["navesta-entrypoint"]
# PORT: hosts like Render set it (default 8000). OCTANE_WORKERS: "auto" = 2 per CPU;
# set 2 on small instances (e.g. 512 MB) so the workers fit in memory.
CMD ["sh", "-c", "exec php artisan octane:frankenphp --host=0.0.0.0 --port=${PORT:-8000} --workers=${OCTANE_WORKERS:-auto} --max-requests=1000"]
