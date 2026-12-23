# Test runner for the HumHub-bound tests (unit, functional, update) of the
# module: PHP CLI with the extensions HumHub needs, and a HumHub source
# checkout with its development dependencies (Codeception). GD with WebP
# and exiftool also let the cleaner suite run here ("cleaners" argument).
# Used by tests/docker-compose.test.yml, see "Tests" in README.md.
#
# Build arguments:
#   HUMHUB_VERSION  HumHub to test on: a tag (v1.19.6), a branch (develop),
#                   or "latest" (highest stable release)
#   HUMHUB_FROM     optional older HumHub: the update test then installs the
#                   earlier module version on it and updates HumHub too
#   PHP_VERSION     PHP of the runner
#   CACHE_KEY       any value; change it to fetch "latest" or a branch again
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl mariadb-client libimage-exiftool-perl \
        libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev libldap2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" intl zip gd pdo_mysql exif bcmath ldap \
    && rm -rf /var/lib/apt/lists/* \
    && git config --global --add safe.directory '*'

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY install-humhub.sh /usr/local/bin/install-humhub
RUN sed -i "s/\r$//" /usr/local/bin/install-humhub && chmod +x /usr/local/bin/install-humhub

ARG HUMHUB_VERSION=v1.19.6
ARG CACHE_KEY=
RUN install-humhub "$HUMHUB_VERSION" /humhub

ARG HUMHUB_FROM=
RUN if [ -n "$HUMHUB_FROM" ]; then install-humhub "$HUMHUB_FROM" /humhub-from; fi

WORKDIR /module/tests
# The scripts are read from the mounted module, so that changes to them
# need no rebuild.
ENTRYPOINT ["sh", "/module/tests/humhub-tests/run.sh"]
