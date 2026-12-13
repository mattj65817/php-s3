# Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
# Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
# Licensed under the Apache License, Version 2.0.

FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install -j2 pdo_mysql mbstring \
    && a2enmod rewrite headers

WORKDIR /var/www/php-s3
COPY public/ public/
COPY src/ src/
COPY cli/ cli/
COPY LICENSE NOTICE PROVENANCE.md AGENTS.md CLAUDE.md ./
COPY docker/webhooks/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/webhooks/bootstrap.php /usr/local/bin/php-s3-test-bootstrap.php
COPY docker/webhooks/entrypoint.sh /usr/local/bin/php-s3-test-entrypoint
COPY docker/webhooks/worker.sh /usr/local/bin/php-s3-webhook-worker

ENTRYPOINT ["sh", "/usr/local/bin/php-s3-test-entrypoint"]
CMD ["apache2-foreground"]
