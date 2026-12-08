# All-in-one image: PostgreSQL, PHP-FPM, Nginx and the three background processes
# (worker, streamer, scheduler) under one supervisor. Meant to be built on the machine
# that runs it (`docker compose -f compose.prod.yaml up -d --build`). Do not publish it:
# it contains FFmpeg (docs/ARCHITECTURE.md §5, license table).
ARG PHP_VERSION=8.4

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY app ./app
RUN composer dump-autoload --no-dev --optimize --no-scripts --ignore-platform-reqs

FROM php:${PHP_VERSION}-fpm-trixie

# No cluster is created by the package: the data directory lives in the /data volume.
RUN mkdir -p /etc/postgresql-common \
    && printf 'create_main_cluster = false\n' > /etc/postgresql-common/createcluster.conf \
    && apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt trixie-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        postgresql-18 nginx supervisor ffmpeg python3 python3-venv util-linux \
        libicu-dev libpq-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" intl pgsql gd pcntl \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/conf.d/*

COPY tools/requirements.txt /tmp/requirements.txt
RUN python3 -m venv /opt/pms-venv \
    && /opt/pms-venv/bin/pip install --no-cache-dir -r /tmp/requirements.txt \
    && rm /tmp/requirements.txt

WORKDIR /var/www/pms
COPY --from=vendor /app/vendor ./vendor
COPY app ./app
COPY modules ./modules
COPY public ./public
COPY tools ./tools
COPY spark composer.json ./
COPY deploy/nginx /etc/nginx/pms
COPY docker/aio/nginx.conf /etc/nginx/nginx.conf
COPY docker/aio/pms-paths.conf /etc/nginx/pms-env/pms-paths.conf
COPY docker/aio/supervisord.conf /etc/supervisor/conf.d/pms.conf
COPY docker/aio/php-fpm.conf /usr/local/etc/php-fpm.d/zz-pms.conf
COPY docker/aio/php.ini /usr/local/etc/php/conf.d/zz-pms.ini
COPY docker/aio/entrypoint.sh docker/aio/bootstrap.sh docker/aio/run.sh docker/aio/healthcheck.sh docker/aio/spark.sh /usr/local/bin/

# Writable state lives in the volume; the application finds it where it expects it.
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/bootstrap.sh /usr/local/bin/run.sh /usr/local/bin/healthcheck.sh /usr/local/bin/spark.sh \
    && mv /usr/local/bin/entrypoint.sh /usr/local/bin/pms-entrypoint \
    && mv /usr/local/bin/bootstrap.sh /usr/local/bin/pms-bootstrap \
    && mv /usr/local/bin/run.sh /usr/local/bin/pms-run \
    && mv /usr/local/bin/healthcheck.sh /usr/local/bin/pms-healthcheck \
    && mv /usr/local/bin/spark.sh /usr/local/bin/pms-spark \
    && rm -rf writable && ln -s /data/writable writable

# Underscores: environment variables with dots in their names do not survive a shell.
ENV pms_mediaRoots=main:/media/main \
    pms_cachePath=/data/cache \
    pms_pythonPath=/opt/pms-venv/bin/python

VOLUME /data
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=120s --retries=3 CMD ["pms-healthcheck"]
ENTRYPOINT ["pms-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
