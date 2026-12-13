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

namespace PhpS3\Tests\Unit;

use PhpS3\Admin\AdminKernel;
use PhpS3\Admin\Views;
use PhpS3\Http\Request;
use PhpS3\Meta\AccessKeyRepository;
use PhpS3\Meta\BucketRepository;
use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\Meta\ObjectRepository;
use PhpS3\Meta\QuotaRepository;
use PhpS3\Meta\SessionRepository;
use PhpS3\Meta\UserRepository;
use PhpS3\Meta\WebhookRepository;
use PhpS3\Storage\LocalFilesystemStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminAccessKeyTest extends TestCase
{
    private Database $db;
    private AccessKeyRepository $keys;
    private AdminKernel $kernel;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/php_s3_keys_' . bin2hex(random_bytes(8));
        $this->db = new Database(['dsn' => 'sqlite::memory:', 'username' => '', 'password' => '']);
        $pdo = $this->db->pdo();
        $pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, status TEXT, email TEXT, quota_bytes INTEGER, session_version INTEGER)');
        $pdo->exec('CREATE TABLE buckets (id INTEGER PRIMARY KEY, name TEXT, owner_id INTEGER, created_at TEXT)');
        $pdo->exec('CREATE TABLE user_sessions (token_hash TEXT, user_id INTEGER, created_at TEXT, last_seen_at TEXT, ip_masked TEXT, ua_hash TEXT, revoked_at TEXT)');
        $pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, event_at TEXT, event_type TEXT, user_id INTEGER, username TEXT, ip_masked TEXT, ua_hash TEXT, details_json TEXT)');
        $pdo->exec('CREATE TABLE access_keys (id INTEGER PRIMARY KEY, access_key_id TEXT, secret_encrypted BLOB, owner_id INTEGER, description TEXT, allowed_buckets TEXT, permissions TEXT, enabled INTEGER, created_at TEXT, last_used_at TEXT)');
        $pdo->exec("INSERT INTO users VALUES (1, 'owner', 'admin', 'active', NULL, NULL, 1)");
        $pdo->exec("INSERT INTO buckets VALUES (1, 'photos', 1, UTC_TIMESTAMP()), (2, 'backups', 1, UTC_TIMESTAMP()), (3, 'private', 2, UTC_TIMESTAMP())");
        session_start();
        $_SESSION = [
            'user_id' => 1, 'role' => 'admin', 'csrf' => 'test-csrf', 'session_version' => 1,
            'session_hash' => (new SessionRepository($this->db))->register(1, session_id(), null, null),
        ];
        $crypto = new Crypto(str_repeat('ab', 32));
        $this->keys = new AccessKeyRepository($this->db, $crypto);
        $this->kernel = new AdminKernel(
            $this->db, new UserRepository($this->db), $this->keys,
            new BucketRepository($this->db), new ObjectRepository($this->db),
            new LocalFilesystemStorage($this->root), new QuotaRepository($this->db), new WebhookRepository($this->db, $crypto),
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        if (is_dir($this->root)) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
    }

    private function create(array $fields, string $route = '/_admin/keys'): void
    {
        $request = php_s3_test_request('POST', $route, ['content-type' => 'application/x-www-form-urlencoded']);
        $body = fopen('php://temp', 'w+b');
        fwrite($body, http_build_query($fields + ['_csrf' => 'test-csrf', 'action' => 'create', 'description' => 'test']));
        rewind($body);
        (new \ReflectionProperty(Request::class, 'bodyStream'))->setValue($request, $body);
        self::assertSame($route, $this->kernel->handle($request)->headers['Location']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function emptyFields(): iterable
    {
        yield 'empty' => [['allowed_buckets' => '']];
        yield 'missing' => [[]];
        yield 'spaces and commas' => [['allowed_buckets' => ' , ']];
        yield 'empty selection' => [['allowed_buckets' => ['']]];
    }

    #[DataProvider('emptyFields')]
    public function testAdministratorMustNotLeaveBucketsEmpty(array $fields): void
    {
        $this->create($fields);
        self::assertSame('Enter * to allow all buckets, or one or more bucket names.', $_SESSION['flash']);
        self::assertSame([], $this->keys->allForOwner(1));
    }

    public function testAdministratorAllowsAllBucketsWithAsterisk(): void
    {
        $this->create(['allowed_buckets' => ' * ']);
        $keys = $this->keys->allForOwner(1);
        self::assertCount(1, $keys);
        self::assertNull($keys[0]['allowed_buckets']);
    }

    public function testAdministratorAllowsListedBuckets(): void
    {
        $this->create(['allowed_buckets' => 'photos, backups']);
        $keys = $this->keys->allForOwner(1);
        self::assertCount(1, $keys);
        self::assertSame(['photos', 'backups'], $keys[0]['allowed_buckets']);
    }

    #[DataProvider('emptyFields')]
    public function testOtherUserMustChooseAnOwnedBucket(array $fields): void
    {
        $this->db->run("UPDATE users SET role = 'user' WHERE id = 1");
        $_SESSION['role'] = 'user';
        foreach ([$fields, ['allowed_buckets' => '*'], ['allowed_buckets' => ['*']], ['allowed_buckets' => ['private']]] as $refused) {
            $_SESSION['flash'] = null;
            $this->create($refused, '/_console/keys');
            self::assertStringContainsString('buckets owned by this account.', $_SESSION['flash']);
            self::assertSame([], $this->keys->allForOwner(1));
        }
    }

    public function testStoredEmptyListStaysWithoutAccess(): void
    {
        $created = $this->keys->create(1, 'stored before the fix', []);
        self::assertSame([], $this->keys->find($created['access_key_id'])['allowed_buckets']);
    }

    public function testAdministratorFormSaysHowToAllowAllBuckets(): void
    {
        $body = Views::keys(['id' => 1, 'username' => 'owner', 'role' => 'admin'], [], 'test-csrf')->body;
        self::assertStringContainsString('Allowed buckets (comma-separated, * = all)', $body);
        self::assertStringContainsString('Enter * for all buckets', $body);
        self::assertStringNotContainsString('empty = all', $body);
        self::assertStringNotContainsString('Leave empty', $body);
    }
}
