# WP-CLI + composer pour l'environnement de dev (tests, seed, cron).
FROM wordpress:cli-php8.2
USER root
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# mariadb-connector-c : plugin caching_sha2_password pour `wp db` avec MySQL 8.
RUN apk add --no-cache git unzip mariadb-connector-c
USER 33:33
