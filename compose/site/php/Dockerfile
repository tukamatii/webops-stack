FROM php:8.5.13-fpm-trixie

ARG WP_CLI_VERSION=3.0.1
ARG WP_CLI_SHA512=1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfcgi-bin \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath exif gd intl mysqli pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

RUN curl -fsSLo /usr/local/bin/wp "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar" \
    && echo "${WP_CLI_SHA512}  /usr/local/bin/wp" | sha512sum -c - \
    && chmod 755 /usr/local/bin/wp

ENV WP_CLI_CACHE_DIR=/tmp/wp-cli-cache

COPY php.ini /usr/local/etc/php/conf.d/zz-site.ini
COPY zz-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf
