# Development image only. Do not publish: it contains FFmpeg (see docs/ARCHITECTURE.md §5).
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-fpm-trixie

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ffmpeg python3 python3-venv unzip \
        libicu-dev libpq-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" intl pgsql gd pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY tools/requirements.txt /tmp/requirements.txt
RUN python3 -m venv /opt/pms-venv \
    && /opt/pms-venv/bin/pip install --no-cache-dir -r /tmp/requirements.txt

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php/zz-pms.conf /usr/local/etc/php-fpm.d/zz-pms.conf
COPY docker/php/entrypoint.sh /usr/local/bin/pms-entrypoint
RUN chmod +x /usr/local/bin/pms-entrypoint

ENV COMPOSER_ALLOW_SUPERUSER=1
# Underscores: see compose.yaml.
ENV pms_pythonPath=/opt/pms-venv/bin/python
WORKDIR /var/www/pms
ENTRYPOINT ["pms-entrypoint"]
CMD ["php-fpm"]
