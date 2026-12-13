#!/bin/sh
# Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
# Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
# Licensed under the Apache License, Version 2.0.

set -eu
install -d -o www-data -g www-data -m 0750 /var/lib/php-s3 /var/lib/php-s3/data
php /usr/local/bin/php-s3-test-bootstrap.php
chown www-data:www-data /var/lib/php-s3/config.php
exec "$@"
