ARG PHP_VERSION=8.3

FROM composer:2 AS composer

FROM php:${PHP_VERSION}-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install pcntl pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer

# The container has its own vendor/ (a volume per PHP version) and must not touch the host's composer.lock,
# which may be resolved for another PHP version. Dependencies are resolved without a lock file instead.
ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_ROOT_VERSION=dev-main
RUN mkdir -p $COMPOSER_HOME \
    && echo '{"config": {"lock": false}}' > $COMPOSER_HOME/config.json \
    && chmod -R 0777 $COMPOSER_HOME

# A new vendor volume takes over the permissions of this directory, so any host user can install into it.
RUN mkdir -p /app/vendor && chmod 0777 /app/vendor

WORKDIR /app
