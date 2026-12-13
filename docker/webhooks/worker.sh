#!/bin/sh
# Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
# Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
# Licensed under the Apache License, Version 2.0.

while true; do
    if ! php /var/www/php-s3/cli/php-s3.php webhook:deliver; then
        printf '%s\n' 'Webhook worker failed; trying again in 60 seconds.' >&2
    fi
    sleep 60
done
