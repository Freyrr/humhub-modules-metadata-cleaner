# Test runner for the HumHub-bound tests (unit and functional) of the
# module: PHP CLI with the extensions HumHub needs, and a HumHub source
# checkout with its development dependencies (Codeception). GD with WebP
# and exiftool also let the cleaner suite run here ("cleaners" argument).
# Used by tests/docker-compose.test.yml, see "Tests" in README.md.
FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip mariadb-client libimage-exiftool-perl \
        libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev libldap2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" intl zip gd pdo_mysql exif bcmath ldap \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG HUMHUB_VERSION=v1.19.5
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN git clone --depth 1 --branch "$HUMHUB_VERSION" https://github.com/humhub/humhub.git /humhub \
    && cd /humhub \
    && composer install --no-interaction --no-progress \
    && mkdir -p /humhub/protected/runtime /humhub/uploads /humhub/assets

COPY run.sh /usr/local/bin/run-humhub-tests
RUN sed -i "s/\r$//" /usr/local/bin/run-humhub-tests && chmod +x /usr/local/bin/run-humhub-tests

WORKDIR /module/tests
ENTRYPOINT ["run-humhub-tests"]
