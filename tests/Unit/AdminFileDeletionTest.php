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
use PhpS3\Http\Request;
use PhpS3\Http\Response;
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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminFileDeletionTest extends TestCase
{
    private Database $db;
    private AdminKernel $kernel;
    private LocalFilesystemStorage $storage;
    private WebhookRepository $webhooks;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/php_s3_delete_' . bin2hex(random_bytes(8));
        $this->storage = new LocalFilesystemStorage($this->root);
        $this->db = new Database(['dsn' => 'sqlite::memory:', 'username' => '', 'password' => '']);
        $pdo = $this->db->pdo();
        $pdo->exec('PRAGMA case_sensitive_like = ON');
        $pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, status TEXT, email TEXT, quota_bytes INTEGER, session_version INTEGER)');
        $pdo->exec('CREATE TABLE buckets (id INTEGER PRIMARY KEY, name TEXT, owner_id INTEGER, created_at TEXT)');
        $pdo->exec('CREATE TABLE objects (id INTEGER PRIMARY KEY, bucket_id INTEGER, object_key TEXT, storage_path TEXT, size INTEGER, etag TEXT, content_type TEXT, content_encoding TEXT, content_disposition TEXT, cache_control TEXT, content_language TEXT, user_metadata TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE quota_reservations (owner_id INTEGER, purpose TEXT, object_bucket_id INTEGER, object_key TEXT, replacement_bytes INTEGER, expires_at TEXT)');
        $pdo->exec('CREATE TABLE user_sessions (token_hash TEXT, user_id INTEGER, created_at TEXT, last_seen_at TEXT, ip_masked TEXT, ua_hash TEXT, revoked_at TEXT)');
        $pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, event_at TEXT, event_type TEXT, user_id INTEGER, username TEXT, ip_masked TEXT, ua_hash TEXT, details_json TEXT)');
        $pdo->exec('CREATE TABLE webhooks (id INTEGER PRIMARY KEY, owner_id INTEGER, url TEXT, token_encrypted BLOB, events TEXT, key_prefix TEXT, key_suffix TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE webhook_buckets (webhook_id INTEGER, bucket_id INTEGER)');
        $pdo->exec('CREATE TABLE webhook_queue (id INTEGER PRIMARY KEY, webhook_id INTEGER, body TEXT, created_at INTEGER, next_attempt INTEGER)');
        $pdo->exec("INSERT INTO users VALUES (1, 'owner', 'admin', 'active', NULL, NULL, 1)");
        $pdo->exec("INSERT INTO buckets VALUES (1, 'demo-bucket', 1, UTC_TIMESTAMP()), (2, 'other-bucket', 2, UTC_TIMESTAMP())");
        session_start();
        $_SESSION = [
            'user_id' => 1, 'role' => 'admin', 'csrf' => 'test-csrf', 'session_version' => 1,
            'session_hash' => (new SessionRepository($this->db))->register(1, session_id(), null, null),
        ];
        $this->webhooks = new WebhookRepository($this->db, new Crypto(str_repeat('ab', 32)));
        $this->kernel = new AdminKernel(
            $this->db, new UserRepository($this->db), new AccessKeyRepository($this->db, new Crypto(str_repeat('ab', 32))),
            new BucketRepository($this->db), new ObjectRepository($this->db),
            $this->storage, new QuotaRepository($this->db), $this->webhooks,
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    private function put(string $key, int $bucketId = 1): string
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "sample\n");
        rewind($stream);
        $staged = $this->storage->stage($stream, 7);
        fclose($stream);
        $path = $this->storage->commit($bucketId === 1 ? 'demo-bucket' : 'other-bucket', $key, $staged);
        $this->db->run('INSERT INTO objects (bucket_id, object_key, storage_path, size, etag, updated_at)
            VALUES (?, ?, ?, 7, ?, UTC_TIMESTAMP())', [$bucketId, $key, $path, md5("sample\n")]);
        return $path;
    }

    private function delete(array $fields, string $route = '/_admin/files'): Response
    {
        $request = php_s3_test_request('POST', $route, ['content-type' => 'application/x-www-form-urlencoded']);
        $body = fopen('php://temp', 'w+b');
        fwrite($body, http_build_query($fields + [
            '_csrf' => 'test-csrf', 'bucket' => 'demo-bucket', 'prefix' => '', 'action' => 'delete_selected',
        ]));
        rewind($body);
        (new \ReflectionProperty(Request::class, 'bodyStream'))->setValue($request, $body);
        return $this->kernel->handle($request);
    }

    public function testOwnerManagesPublicFoldersFromTheFilePage(): void
    {
        $this->db->pdo()->exec('ALTER TABLE buckets ADD COLUMN public_prefixes_json TEXT');
        $stored = fn (int $id): ?string => $this->db->one('SELECT public_prefixes_json AS p FROM buckets WHERE id = ?', [$id])['p'];
        $save = fn (array $fields): Response => $this->delete($fields + ['action' => 'public_prefixes']);

        self::assertSame(303, $save(['public_prefixes' => "public/pictures\r\n"])->status);
        self::assertSame('["public/pictures/"]', $stored(1));
        self::assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS c FROM audit_log WHERE event_type = 'bucket.public_prefixes_changed'")['c']);

        $page = $this->kernel->handle(php_s3_test_request('GET', '/_admin/files?bucket=demo-bucket', ['Host' => 's3.example.test']));
        self::assertStringContainsString('http://s3.example.test/demo-bucket/public/pictures/', $page->body);
        self::assertStringContainsString("\npublic/pictures/</textarea>", $page->body);

        // Invalid or absent input leaves the saved list alone.
        $save(['public_prefixes' => '/']);
        self::assertStringContainsString('must not start with', $_SESSION['flash']);
        $save([]);
        self::assertSame('["public/pictures/"]', $stored(1));

        // Another account's bucket is refused.
        $save(['bucket' => 'other-bucket', 'public_prefixes' => 'public/']);
        self::assertNull($stored(2));

        $save(['public_prefixes' => '']);
        self::assertNull($stored(1));
    }

    public function testMixedSelectionDeletesDescendantsAndPreservesOtherObjects(): void
    {
        $removed = [];
        foreach (['root.txt', 'photos/', 'photos/a.txt', 'photos/deep/b.txt', 'photos/deep/more/c.txt'] as $key) {
            $removed[] = $this->put($key);
        }
        foreach (['keep.txt', 'photos', 'photos-other/a.txt', 'Photos/a.txt'] as $key) {
            $this->put($key);
        }
        $this->put('photos/private.txt', 2);
        $this->db->run("INSERT INTO quota_reservations VALUES (1, 'object', 1, 'photos/a.txt', 7, '2999-01-01')");

        $response = $this->delete(['keys' => ['root.txt', 'photos/a.txt', 'root.txt'], 'prefixes' => ['photos/', 'photos/deep/']]);

        self::assertSame(303, $response->status);
        self::assertSame('5 object(s) deleted.', $_SESSION['flash']);
        self::assertSame(4, (new ObjectRepository($this->db))->countInBucket(1));
        self::assertSame(1, (new ObjectRepository($this->db))->countInBucket(2));
        self::assertSame(0, (int) $this->db->one('SELECT replacement_bytes FROM quota_reservations')['replacement_bytes']);
        self::assertSame(5, (int) $this->db->one("SELECT COUNT(*) AS c FROM audit_log WHERE event_type = 'object.delete'")['c']);
        foreach ($removed as $path) {
            self::assertFileDoesNotExist($this->root . '/' . $path);
        }
    }

    public function testBulkFolderDeletionQueuesOneEventPerMatchingDeletedObject(): void
    {
        $this->webhooks->create(1, 'https://example.test/events', 'token', [1], ['DELETE'], 'photos/');
        $this->put('photos/a.txt');
        $this->put('photos/deep/b.txt');
        $this->put('root.txt');
        $this->delete(['keys' => ['photos/a.txt', 'missing.txt', 'root.txt'], 'prefixes' => ['photos/']]);

        self::assertSame('3 object(s) deleted.', $_SESSION['flash']);
        $events = array_map(
            static fn (array $row): array => json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR),
            $this->db->all('SELECT body FROM webhook_queue ORDER BY id'),
        );
        self::assertSame(['demo-bucket/photos/a.txt', 'demo-bucket/photos/deep/b.txt'], array_column($events, 'Key'));
        self::assertSame(['s3:ObjectRemoved:Delete', 's3:ObjectRemoved:Delete'], array_column($events, 'EventName'));
    }

    public function testPrefixDeletionContinuesBeyondListingPagesInUserConsole(): void
    {
        $this->db->run("UPDATE users SET role = 'user' WHERE id = 1");
        $_SESSION['role'] = 'user';
        for ($i = 0; $i < 1005; ++$i) {
            $this->put(sprintf('large/deep/%04d.txt', $i));
        }
        $this->put('keep.txt');
        $response = $this->delete(['prefixes' => ['large/']], '/_console/files');
        self::assertSame(303, $response->status);
        self::assertSame('1005 object(s) deleted.', $_SESSION['flash']);
        self::assertSame(1, (new ObjectRepository($this->db))->countInBucket(1));
    }

    public function testInvalidSelectionsCannotDeleteAnyObjects(): void
    {
        $this->put('keep.txt');
        foreach ([['prefixes' => ['']], ['prefixes' => ['keep']], ['prefixes' => ['/']], ['keys' => 'keep.txt'], ['keys' => ["bad\nkey"]], []] as $invalid) {
            $this->delete($invalid === [] ? [] : $invalid + ['keys' => ['keep.txt']]);
            self::assertSame(1, (new ObjectRepository($this->db))->countInBucket(1));
            self::assertStringContainsString('operation failed', $_SESSION['flash']);
        }
    }

    public function testUnownedBucketAndUnauthenticatedRequestsCannotDelete(): void
    {
        $this->put('private.txt', 2);
        $this->delete(['bucket' => 'other-bucket', 'keys' => ['private.txt']]);
        self::assertSame(1, (new ObjectRepository($this->db))->countInBucket(2));
        $_SESSION = [];
        $response = $this->delete(['bucket' => 'other-bucket', 'prefixes' => ['private/']]);
        self::assertSame('/_admin/login', $response->headers['Location']);
        self::assertSame(1, (new ObjectRepository($this->db))->countInBucket(2));
    }

    public function testExactKeysRetainWhitespaceAndMissingObjectsAreHarmless(): void
    {
        $this->put(' spaced.txt ');
        $this->put('spaced.txt');
        $this->delete(['keys' => [' spaced.txt ', 'missing.txt']]);
        self::assertSame('1 object(s) deleted.', $_SESSION['flash']);
        self::assertNotNull((new ObjectRepository($this->db))->get(1, 'spaced.txt'));
        $this->delete(['prefixes' => ['missing/']]);
        self::assertSame('0 object(s) deleted.', $_SESSION['flash']);
    }

    public function testPrefixWildcardCharactersAreLiteral(): void
    {
        $this->put('rate%_!/nested/file.txt');
        $this->put('rateXYZ/nested/file.txt');
        $this->delete(['prefixes' => ['rate%_!/']]);
        self::assertSame('1 object(s) deleted.', $_SESSION['flash']);
        self::assertNotNull((new ObjectRepository($this->db))->get(1, 'rateXYZ/nested/file.txt'));
    }
}
