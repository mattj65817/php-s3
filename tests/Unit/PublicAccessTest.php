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

use PhpS3\Auth\PresignedUrl;
use PhpS3\Http\Response;
use PhpS3\Kernel;
use PhpS3\Meta\AccessKeyRepository;
use PhpS3\Meta\BucketRepository;
use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\S3\PublicPrefixes;
use PhpS3\Storage\LocalFilesystemStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Public folders through the whole kernel: what an unsigned client can and cannot reach. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicAccessTest extends TestCase
{
    private const APP_KEY = 'abababababababababababababababababababababababababababababababab';

    private Database $db;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/php_s3_public_' . bin2hex(random_bytes(8));
        mkdir($this->root, 0750, true);
        // Kernel builds its services from the config file; php_s3_config()
        // reads it on first use in this (separate) process.
        file_put_contents($this->root . '/config.php', '<?php return ' . var_export([
            'installed' => true,
            'region' => 'us-east-1',
            'data_root' => $this->root . '/data',
            'secret_key' => self::APP_KEY,
            'db' => ['dsn' => 'sqlite:' . $this->root . '/db.sqlite', 'username' => '', 'password' => ''],
        ], true) . ';');
        putenv('PHPS3_CONFIG=' . $this->root . '/config.php');

        $this->db = Database::fromAppConfig();
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, status TEXT)');
        $pdo->exec('CREATE TABLE buckets (id INTEGER PRIMARY KEY, name TEXT, owner_id INTEGER, created_at TEXT, cors_json TEXT, public_prefixes_json TEXT)');
        $pdo->exec('CREATE TABLE objects (id INTEGER PRIMARY KEY, bucket_id INTEGER, object_key TEXT, storage_path TEXT, size INTEGER, etag TEXT, content_type TEXT, content_encoding TEXT, content_disposition TEXT, cache_control TEXT, content_language TEXT, user_metadata TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE access_keys (id INTEGER PRIMARY KEY, access_key_id TEXT, secret_encrypted BLOB, owner_id INTEGER, description TEXT, allowed_buckets TEXT, permissions TEXT, enabled INTEGER, created_at TEXT, last_used_at TEXT)');
        $pdo->exec('CREATE TABLE webhooks (id INTEGER PRIMARY KEY, owner_id INTEGER, url TEXT, token_encrypted BLOB, events TEXT, key_prefix TEXT, key_suffix TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE webhook_buckets (webhook_id INTEGER, bucket_id INTEGER)');
        $pdo->exec('CREATE TABLE webhook_queue (id INTEGER PRIMARY KEY, webhook_id INTEGER, body TEXT, created_at INTEGER, next_attempt INTEGER)');
        $pdo->exec("INSERT INTO users VALUES (1, 'owner', 'active')");
        $pdo->exec("INSERT INTO buckets (id, name, owner_id) VALUES (1, 'my-bucket', 1), (2, 'other-bucket', 1)");

        (new BucketRepository($this->db))->putPublicPrefixes(1, PublicPrefixes::fromText('public/pictures/'));
        $this->put(1, 'my-bucket', 'public/pictures/a b.png', 'image');
        $this->put(1, 'my-bucket', 'public/pictures-private/a.png', 'secret');
        $this->put(1, 'my-bucket', 'secret.txt', 'secret');
        $this->put(2, 'other-bucket', 'public/pictures/a.png', 'secret');
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testUnsignedGetAndHeadOfAPublicObject(): void
    {
        $get = $this->request('GET', '/my-bucket/public/pictures/a%20b.png');
        self::assertSame(200, $get->status);
        self::assertSame('image/png', $get->headers['Content-Type']);
        self::assertSame('image', file_get_contents((string) $get->filePath));

        $head = $this->request('HEAD', '/my-bucket/public/pictures/a%20b.png');
        self::assertSame(200, $head->status);
        self::assertSame('5', $head->headers['Content-Length']);
        self::assertNull($head->filePath);

        // Cache-busting query strings are common on image URLs.
        self::assertSame(200, $this->request('GET', '/my-bucket/public/pictures/a%20b.png?v=2')->status);
        self::assertSame(206, $this->request('GET', '/my-bucket/public/pictures/a%20b.png', ['Range' => 'bytes=0-1'])->status);
    }

    public function testMissingObjectInAPublicFolderIsNotFound(): void
    {
        $this->assertError(404, 'NoSuchKey', $this->request('GET', '/my-bucket/public/pictures/nope.png'));
    }

    #[DataProvider('privateRequests')]
    public function testEverythingElseStillNeedsASignature(string $method, string $uri): void
    {
        $this->assertError(400, 'MissingSecurityHeader', $this->request($method, $uri));
    }

    public static function privateRequests(): iterable
    {
        yield 'private object' => ['GET', '/my-bucket/secret.txt'];
        yield 'private object, HEAD' => ['HEAD', '/my-bucket/secret.txt'];
        yield 'missing private object' => ['GET', '/my-bucket/nope.txt'];
        yield 'sibling folder' => ['GET', '/my-bucket/public/pictures-private/a.png'];
        yield 'same key, other bucket' => ['GET', '/other-bucket/public/pictures/a.png'];
        yield 'missing bucket' => ['GET', '/no-such-bucket/public/pictures/a.png'];
        yield 'invalid bucket' => ['GET', '/MY-BUCKET/public/pictures/a%20b.png'];
        yield 'folder itself' => ['GET', '/my-bucket/public/pictures/'];
        yield 'list bucket' => ['GET', '/my-bucket?prefix=public/pictures/'];
        yield 'list buckets' => ['GET', '/'];
        yield 'upload' => ['PUT', '/my-bucket/public/pictures/a%20b.png'];
        yield 'delete' => ['DELETE', '/my-bucket/public/pictures/a%20b.png'];
        yield 'batch delete' => ['POST', '/my-bucket?delete'];
        yield 'start multipart' => ['POST', '/my-bucket/public/pictures/a%20b.png?uploads'];
        yield 'list parts' => ['GET', '/my-bucket/public/pictures/a%20b.png?uploadId=x'];
    }

    public function testDotSegmentsCannotLeaveAPublicFolder(): void
    {
        foreach (['public/pictures/../../secret.txt', 'public/pictures/%2e%2e/%2e%2e/secret.txt', 'public/pictures/..%2F..%2Fsecret.txt'] as $path) {
            $this->assertError(404, 'NoSuchKey', $this->request('GET', '/my-bucket/' . $path));
        }
    }

    public function testCredentialsAreVerifiedEvenOnAPublicObject(): void
    {
        $key = (new AccessKeyRepository($this->db, new Crypto(self::APP_KEY)))->create(1, 'test', null);
        $url = PresignedUrl::get('http://localhost', 'us-east-1', 'my-bucket', 'public/pictures/a b.png', $key['access_key_id'], $key['secret_access_key'], 60);
        $uri = substr($url, strlen('http://localhost'));

        self::assertSame(200, $this->request('GET', $uri)->status);
        $tampered = (string) preg_replace('/X-Amz-Signature=[0-9a-f]+/', 'X-Amz-Signature=' . str_repeat('0', 64), $uri);
        $this->assertError(403, 'SignatureDoesNotMatch', $this->request('GET', $tampered));

        $object = '/my-bucket/public/pictures/a%20b.png';
        self::assertGreaterThanOrEqual(400, $this->request('GET', $object, ['Authorization' => 'garbage'])->status);
        self::assertGreaterThanOrEqual(400, $this->request('GET', $object . '?X-Amz-Signature=0')->status);
        self::assertGreaterThanOrEqual(400, $this->request('GET', $object . '?AWSAccessKeyId=a&Signature=b')->status);
    }

    public function testAccessEndsWhenTheFolderIsRemovedOrTheOwnerSuspended(): void
    {
        $uri = '/my-bucket/public/pictures/a%20b.png';
        $this->db->run("UPDATE users SET status = 'suspended'");
        self::assertSame(400, $this->request('GET', $uri)->status);
        $this->db->run("UPDATE users SET status = 'active'");
        self::assertSame(200, $this->request('GET', $uri)->status);

        (new BucketRepository($this->db))->putPublicPrefixes(1, PublicPrefixes::none());
        self::assertSame(400, $this->request('GET', $uri)->status);
    }

    public function testPublicDownloadsEmitGetWebhooksAsAnonymous(): void
    {
        $this->db->pdo()->exec("INSERT INTO webhooks (id, owner_id, url, events, key_prefix, key_suffix) VALUES (1, 1, 'https://example.test', 'GET', '', '')");
        $this->db->pdo()->exec('INSERT INTO webhook_buckets VALUES (1, 1)');

        $this->request('GET', '/my-bucket/public/pictures/a%20b.png');

        $row = $this->db->one('SELECT body FROM webhook_queue');
        self::assertSame('anonymous', json_decode((string) $row['body'], true)['Records'][0]['userIdentity']['principalId']);
    }

    /* --------------------------------------------------------- helpers */

    /** @param array<string, string> $headers */
    private function request(string $method, string $uri, array $headers = []): Response
    {
        return (new Kernel())->handle(php_s3_test_request($method, $uri, ['Host' => 'localhost'] + $headers));
    }

    private function assertError(int $status, string $code, Response $response): void
    {
        self::assertSame($status, $response->status, $response->body);
        self::assertStringContainsString("<Code>{$code}</Code>", $response->body);
        self::assertNull($response->filePath);
    }

    private function put(int $bucketId, string $bucket, string $key, string $body): void
    {
        $storage = new LocalFilesystemStorage($this->root . '/data');
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $body);
        rewind($stream);
        $staged = $storage->stage($stream, strlen($body));
        fclose($stream);
        $this->db->run(
            "INSERT INTO objects (bucket_id, object_key, storage_path, size, etag, content_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'image/png', datetime('now'), datetime('now'))",
            [$bucketId, $key, $storage->commit($bucket, $key, $staged), $staged->size, $staged->md5],
        );
    }
}
