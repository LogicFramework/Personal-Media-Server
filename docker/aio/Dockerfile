# All-in-one image: PHP-FPM, Nginx and the three background processes (worker, streamer,
# scheduler) under one supervisor; the database is a SQLite file in the /data volume (ADR-18). Meant to be built on the machine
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

RUN apt-get update     && apt-get install -y --no-install-recommends         nginx supervisor ffmpeg python3 python3-venv util-linux libcap2-bin         libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev     && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype     && docker-php-ext-install -j"$(nproc)" intl gd pcntl     && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/conf.d/*

# VAAPI drivers for hardware video conversion with Intel or AMD graphics (docs/DEPLOYMENT.md). Not
# installed unless asked for: Mesa is large, and software conversion needs neither. Intel's driver
# exists for x86-64 only. NVIDIA needs no package here: its toolkit brings the driver in.
ARG PMS_VAAPI=false
RUN if [ "$PMS_VAAPI" = true ]; then \
        packages=mesa-va-drivers; \
        [ "$(dpkg --print-architecture)" != amd64 ] || packages="$packages intel-media-va-driver"; \
        apt-get update && apt-get install -y --no-install-recommends $packages && rm -rf /var/lib/apt/lists/*; \
    fi

# Caddy (Apache-2.0) gets and renews the certificate when PMS_TLS_DOMAIN is set, or issues one
# from its own authority with PMS_TLS_INTERNAL. It may bind port 80
# and 443 without being root.
COPY --from=caddy:2 /usr/bin/caddy /usr/bin/caddy
RUN setcap cap_net_bind_service=+ep /usr/bin/caddy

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
COPY docker/aio/entrypoint.sh docker/aio/bootstrap.sh docker/aio/run.sh docker/aio/healthcheck.sh docker/aio/spark.sh docker/aio/tls-config.sh docker/aio/caddy.sh docker/aio/backup.sh docker/aio/media-config.sh /usr/local/bin/
COPY deploy/backup/pms-backup.sh /usr/local/lib/pms/pms-backup.sh

# Writable state lives in the volume; the application finds it where it expects it.
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/bootstrap.sh /usr/local/bin/run.sh /usr/local/bin/healthcheck.sh /usr/local/bin/spark.sh /usr/local/bin/tls-config.sh /usr/local/bin/caddy.sh /usr/local/bin/backup.sh /usr/local/bin/media-config.sh \
    && mv /usr/local/bin/backup.sh /usr/local/bin/pms-backup \
    && mv /usr/local/bin/entrypoint.sh /usr/local/bin/pms-entrypoint \
    && mv /usr/local/bin/bootstrap.sh /usr/local/bin/pms-bootstrap \
    && mv /usr/local/bin/run.sh /usr/local/bin/pms-run \
    && mv /usr/local/bin/healthcheck.sh /usr/local/bin/pms-healthcheck \
    && mv /usr/local/bin/spark.sh /usr/local/bin/pms-spark \
    && mv /usr/local/bin/tls-config.sh /usr/local/bin/pms-tls-config \
    && mv /usr/local/bin/caddy.sh /usr/local/bin/pms-caddy \
    && mv /usr/local/bin/media-config.sh /usr/local/bin/pms-media-config \
    && rm -rf writable && ln -s /data/writable writable \
    && mkdir -p /backup

# Underscores: environment variables with dots in their names do not survive a shell. The media
# roots are worked out at every start (entrypoint.sh).
ENV pms_cachePath=/data/cache \
    pms_pythonPath=/opt/pms-venv/bin/python \
    XDG_DATA_HOME=/data/caddy/data \
    XDG_CONFIG_HOME=/data/caddy/config

# The revision this image was built from (install.sh and the updater pass it). Last, so that a new
# revision does not rebuild the layers above.
ARG PMS_COMMIT=
ENV PMS_COMMIT=${PMS_COMMIT}
# The release a published image belongs to (0.3.0); empty for a build from source. The update check
# compares a published image with the newest release instead of the latest revision on main.
ARG PMS_RELEASE=
ENV PMS_RELEASE=${PMS_RELEASE}

VOLUME /data
EXPOSE 80 443
HEALTHCHECK --interval=30s --timeout=15s --start-period=120s --retries=3 CMD ["pms-healthcheck"]
ENTRYPOINT ["pms-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
