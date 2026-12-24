FROM php:8.5-fpm

COPY --from=composer/composer:2.11-bin /composer /usr/local/bin/composer

# git, unzip: used by Composer; acl: var/ permissions for the host user (docker-entrypoint.sh);
# libicu-dev: intl; librabbitmq-dev: amqp.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip acl libicu-dev librabbitmq-dev \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install amqp \
    && docker-php-ext-enable amqp \
    && docker-php-ext-install bcmath intl

# The project is bind-mounted from the host and owned by the host user:
# allow git (used by composer) to work in it when running as root.
RUN git config --system --add safe.directory /var/www/html

WORKDIR /var/www/html

# Neither the sources nor vendor/ are baked into the image: the project is bind-mounted
# into /var/www/html, and the one-shot "composer" service installs dependencies into it.
COPY docker/php-fpm/docker-entrypoint.sh docker/php-fpm/worker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh /usr/local/bin/worker-entrypoint.sh

EXPOSE 9000

ENTRYPOINT ["docker-entrypoint.sh"]

CMD ["php-fpm"]
