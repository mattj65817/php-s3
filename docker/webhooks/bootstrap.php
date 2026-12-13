<?php

declare(strict_types=1);

/**
 * Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
 * Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

require '/var/www/php-s3/src/bootstrap.php';

use PhpS3\Meta\BucketRepository;
use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\Meta\Migrations;
use PhpS3\Meta\UserRepository;

$path = '/var/lib/php-s3/config.php';
if (!is_file($path)) {
    $config = [
        'installed' => true,
        'db' => ['dsn' => 'mysql:host=db;dbname=php_s3;charset=utf8mb4', 'username' => 'php_s3', 'password' => 'php-s3-test'],
        'data_root' => '/var/lib/php-s3/data',
        'secret_key' => Crypto::generateMasterKey(),
        'region' => 'us-east-1',
        'log_file' => '/var/lib/php-s3/data/php-s3.log',
    ];
    umask(0027);
    if (file_put_contents($path, "<?php\nreturn " . var_export($config, true) . ";\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not write test configuration.');
    }
}
$db = Database::fromAppConfig();
$applied = (new Migrations($db))->migrate();
$username = getenv('PHPS3_TEST_ADMIN_USERNAME') ?: 'admin';
$user = $db->one('SELECT id FROM users WHERE username = ?', [$username]);
$ownerId = $user === null
    ? (new UserRepository($db))->create($username, getenv('PHPS3_TEST_ADMIN_PASSWORD') ?: 'webhook-test-admin', 'admin')
    : (int) $user['id'];
$buckets = new BucketRepository($db);
if ($buckets->findByName('datasets') === null) {
    $buckets->create('datasets', $ownerId);
}
printf("Test environment ready; schema migrations: %s. Admin account and datasets bucket available.\n", $applied === [] ? 'up to date' : implode(', ', $applied));
