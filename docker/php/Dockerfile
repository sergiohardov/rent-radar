# PHP 8.4 with Apache: production runs LiteSpeed, which reads the same .htaccess files.
FROM php:8.4-apache

# rsync is for deploy/update.sh, which the tests run
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip rsync libicu-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip bcmath \
    && rm -rf /var/lib/apt/lists/*

# Laravel is served from public/ and needs URL rewriting
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN a2enmod rewrite \
    && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY php.ini /usr/local/etc/php/conf.d/zz-hosting.ini

# Cron for containers, runs the Laravel scheduler once a minute (see crontab)
ARG TARGETARCH
ARG SUPERCRONIC_VERSION=v0.2.52
RUN case "${TARGETARCH}" in \
        amd64) sum=e618162b8c48b42027460defcfebf68349011c99c65e263a9965623a035be48f ;; \
        arm64) sum=24b5a952bd025cb4d49f900b9c68e3d7c525e155296b08457cb9bc6514be2a1d ;; \
        *) echo "unsupported arch ${TARGETARCH}" && exit 1 ;; \
    esac \
    && curl -fsSL -o /usr/local/bin/supercronic \
        "https://github.com/aptible/supercronic/releases/download/${SUPERCRONIC_VERSION}/supercronic-linux-${TARGETARCH}" \
    && echo "${sum}  /usr/local/bin/supercronic" | sha256sum -c - \
    && chmod +x /usr/local/bin/supercronic

COPY crontab /etc/crontab

# Composer itself needs more memory than the hosting limit; production never runs it
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_MEMORY_LIMIT=-1
# The container user is root, and Composer turns plugins off for root unless allowed
ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /var/www/html
