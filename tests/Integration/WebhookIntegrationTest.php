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

namespace PhpS3\Tests\Integration;

use PhpS3\Auth\AuthContext;
use PhpS3\Http\Request;
use PhpS3\Meta\BucketRepository;
use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\Meta\Migrations;
use PhpS3\Meta\MultipartRepository;
use PhpS3\Meta\ObjectRepository;
use PhpS3\Meta\WebhookRepository;
use PhpS3\S3\Exception\S3Exception;
use PhpS3\S3\Handlers\MultipartHandler;
use PhpS3\S3\Handlers\ObjectHandler;
use PhpS3\S3\Handlers\ObjectResponder;
use PhpS3\S3\S3Operation;
use PhpS3\Storage\LocalFilesystemStorage;
use PhpS3\Webhook\HttpDelivery;
use PhpS3\Webhook\Worker;
use PHPUnit\Framework\TestCase;

/** Real MySQL schema, object storage and HTTP delivery; uses a disposable database. */
final class WebhookIntegrationTest extends TestCase
{
    private ?Database $admin = null;
    private string $databaseName = '';
    private ?LocalFilesystemStorage $storage = null;
    private Database $db;
    private Crypto $crypto;
    private WebhookRepository $hooks;
    private ObjectHandler $handler;
    private MultipartHandler $multipart;
    private int $owner;
    private int $bucket;

    protected function setUp(): void
    {
        $dsn = getenv('PHPS3_WEBHOOK_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set PHPS3_WEBHOOK_TEST_DSN to a MySQL DSN with CREATE DATABASE permission.');
        }
        $config = ['dsn' => $dsn, 'username' => getenv('PHPS3_WEBHOOK_TEST_USER') ?: 'root', 'password' => getenv('PHPS3_WEBHOOK_TEST_PASSWORD') ?: ''];
        $this->admin = new Database($config);
        $this->databaseName = 'php_s3_webhook_test_' . bin2hex(random_bytes(6));
        $this->admin->run('CREATE DATABASE `' . $this->databaseName . '` CHARACTER SET utf8mb4');
        $config['dsn'] .= ';dbname=' . $this->databaseName;
        $this->db = new Database($config);
        $migrations = new Migrations($this->db);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $migrations->migrate());
        self::assertSame([], $migrations->migrate());
        $this->owner = $this->db->insert("INSERT INTO users (username, password_hash, role, status, created_at) VALUES ('webhook-test', 'unused', 'admin', 'active', UTC_TIMESTAMP())");
        $buckets = new BucketRepository($this->db);
        $this->bucket = $buckets->create('datasets', $this->owner);
        $objects = new ObjectRepository($this->db);
        $this->crypto = new Crypto(str_repeat('ab', 32));
        $this->hooks = new WebhookRepository($this->db, $this->crypto);
        $this->storage = new LocalFilesystemStorage(sys_get_temp_dir() . '/php_s3_webhook_test_' . bin2hex(random_bytes(6)));
        $this->handler = new ObjectHandler($buckets, $objects, $this->storage, new ObjectResponder($this->storage), 10485760, null, $this->hooks);
        $this->multipart = new MultipartHandler($buckets, $objects, new MultipartRepository($this->db), $this->storage, 10485760, null, $this->hooks);
    }

    protected function tearDown(): void
    {
        if ($this->storage !== null) {
            $this->removeDirectory($this->storage->root());
        }
        if ($this->admin !== null && $this->databaseName !== '') {
            $this->admin->run('DROP DATABASE `' . $this->databaseName . '`');
        }
    }

    private function removeDirectory(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $file) {
            if ($file->isDir()) {
                $this->removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($path);
    }

    private function auth(string $payload = 'UNSIGNED-PAYLOAD'): AuthContext
    {
        return new AuthContext('AKIATEST', 'test-secret', $this->owner, null, 'us-east-1', gmdate('Ymd'), $payload, false);
    }

    private function request(string $method, string $key, string $body = '', array $headers = [], string $query = ''): Request
    {
        $request = php_s3_test_request($method, '/datasets/' . rawurlencode($key) . $query, $headers + ['Content-Length' => (string) strlen($body)]);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $body);
        rewind($stream);
        (new \ReflectionProperty(Request::class, 'bodyStream'))->setValue($request, $stream);
        return $request;
    }

    private function put(string $key, string $body = 'image-data'): void
    {
        $request = $this->request('PUT', $key, $body, ['Content-Type' => 'image/gif', 'x-amz-meta-test' => 'value']);
        self::assertSame(200, $this->handler->handle($request, $this->auth(hash('sha256', $body)), 'datasets', $key, S3Operation::ObjectPut)->status);
    }

    private function records(): array
    {
        return array_map(static fn (array $row): array => json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR), $this->db->all('SELECT body FROM webhook_queue ORDER BY id'));
    }

    public function testPutGetDeleteReachRealHttpReceiverWithMinioShapedBodies(): void
    {
        [$process, $pipes, $address] = $this->receiver(3, 202);
        $this->hooks->create($this->owner, 'http://' . $address . '/storage/events', 'dGVzdC10b2tlbg==', [$this->bucket], ['PUT', 'GET', 'DELETE'], 'incoming/', '.gif');
        $key = 'incoming/picture +%.gif';
        $this->put($key);
        $get = $this->handler->handle($this->request('GET', $key), $this->auth(), 'datasets', $key, S3Operation::ObjectGet);
        self::assertSame(200, $get->status);
        self::assertSame('image-data', file_get_contents($get->filePath));
        self::assertSame(204, $this->handler->handle($this->request('DELETE', $key), $this->auth(), 'datasets', $key, S3Operation::ObjectDelete)->status);
        self::assertCount(3, $this->records());
        try {
            $result = (new Worker($this->db, $this->crypto))->run();
            self::assertSame(3, $result['delivered']);
            self::assertSame([], $this->records());
            $requests = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['s3:ObjectCreated:Put', 's3:ObjectAccessed:Get', 's3:ObjectRemoved:Delete'], array_column(array_column($requests, 'body'), 'EventName'));
            foreach ($requests as $request) {
                self::assertStringStartsWith("POST /storage/events HTTP/1.1\r\n", $request['headers']);
                self::assertStringContainsString("Authorization: Bearer dGVzdC10b2tlbg==\r\n", $request['headers']);
                self::assertStringContainsString("Content-Type: application/json\r\n", $request['headers']);
                self::assertSame('datasets/' . $key, $request['body']['Key']);
                self::assertSame(rawurlencode($key), $request['body']['Records'][0]['s3']['object']['key']);
            }
            self::assertSame(md5('image-data'), $requests[0]['body']['Records'][0]['s3']['object']['eTag']);
            self::assertArrayNotHasKey('size', $requests[2]['body']['Records'][0]['s3']['object']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            self::assertSame(0, proc_close($process));
        }
    }

    public function testCopyMultipartAndQuietBatchDeletesQueueOnlyCompletedObjects(): void
    {
        $this->hooks->create($this->owner, 'https://example.test/events', 'token', [$this->bucket], ['PUT', 'DELETE']);
        $this->put('source.gif');
        self::assertSame(200, $this->handler->handle($this->request('PUT', 'copy.gif', '', ['x-amz-copy-source' => '/datasets/source.gif']), $this->auth(), 'datasets', 'copy.gif', S3Operation::ObjectCopy)->status);
        $init = $this->multipart->handle($this->request('POST', 'multi.gif'), $this->auth(), 'datasets', 'multi.gif', S3Operation::MultipartCreate);
        $uploadId = (string) simplexml_load_string($init->body)->UploadId;
        $part = $this->multipart->handle($this->request('PUT', 'multi.gif', 'part-data', [], '?uploadId=' . $uploadId . '&partNumber=1'), $this->auth(), 'datasets', 'multi.gif', S3Operation::MultipartUploadPart);
        self::assertCount(2, $this->records());
        $xml = '<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>' . $part->headers['ETag'] . '</ETag></Part></CompleteMultipartUpload>';
        self::assertSame(200, $this->multipart->handle($this->request('POST', 'multi.gif', $xml, [], '?uploadId=' . $uploadId), $this->auth(), 'datasets', 'multi.gif', S3Operation::MultipartComplete)->status);
        $delete = '<Delete><Quiet>true</Quiet><Object><Key>source.gif</Key></Object><Object><Key>copy.gif</Key></Object><Object><Key>missing.gif</Key></Object></Delete>';
        self::assertSame(200, $this->handler->handle($this->request('POST', '', $delete, [], '?delete'), $this->auth(), 'datasets', null, S3Operation::ObjectsDelete)->status);
        $records = $this->records();
        self::assertSame(['s3:ObjectCreated:Put', 's3:ObjectCreated:Copy', 's3:ObjectCreated:CompleteMultipartUpload', 's3:ObjectRemoved:Delete', 's3:ObjectRemoved:Delete'], array_column($records, 'EventName'));
        self::assertStringEndsWith('-1', $records[2]['Records'][0]['s3']['object']['eTag']);
    }

    public function testHeadConditionalAndFailedOperationsDoNotQueueButRangeReadsDo(): void
    {
        $this->hooks->create($this->owner, 'https://example.test/events', 'token', [$this->bucket], ['PUT', 'GET', 'DELETE']);
        $this->put('file.gif');
        $this->db->run('DELETE FROM webhook_queue');
        self::assertSame(200, $this->handler->handle($this->request('HEAD', 'file.gif'), $this->auth(), 'datasets', 'file.gif', S3Operation::ObjectHead)->status);
        self::assertSame(304, $this->handler->handle($this->request('GET', 'file.gif', '', ['If-None-Match' => '"' . md5('image-data') . '"']), $this->auth(), 'datasets', 'file.gif', S3Operation::ObjectGet)->status);
        foreach ([
            [$this->request('GET', 'missing.gif'), $this->auth(), 'missing.gif', S3Operation::ObjectGet],
            [$this->request('GET', 'file.gif', '', ['Range' => 'bytes=1000-2000']), $this->auth(), 'file.gif', S3Operation::ObjectGet],
            [$this->request('PUT', 'bad.gif', 'bad-body'), $this->auth(str_repeat('0', 64)), 'bad.gif', S3Operation::ObjectPut],
        ] as [$request, $auth, $key, $op]) {
            try {
                $this->handler->handle($request, $auth, 'datasets', $key, $op);
                self::fail('Expected S3 error.');
            } catch (S3Exception) {
                self::assertSame([], $this->records());
            }
        }
        self::assertSame(204, $this->handler->handle($this->request('DELETE', 'missing.gif'), $this->auth(), 'datasets', 'missing.gif', S3Operation::ObjectDelete)->status);
        self::assertSame([], $this->records());
        self::assertSame(206, $this->handler->handle($this->request('GET', 'file.gif', '', ['Range' => 'bytes=0-1']), $this->auth(), 'datasets', 'file.gif', S3Operation::ObjectGet)->status);
        self::assertSame('2', $this->records()[0]['Records'][0]['responseElements']['content-length']);
        self::assertSame(10, $this->records()[0]['Records'][0]['s3']['object']['size']);
    }

    public function testHttpRedirectIsNotFollowedAndBearerIsNotForwarded(): void
    {
        [$process, $pipes, $address] = $this->receiver(1, 302);
        try {
            self::assertSame(302, (new HttpDelivery())->post('http://' . $address . '/events', 'token', '{}'));
            self::assertCount(1, json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            self::assertSame(0, proc_close($process));
        }
    }

    private function receiver(int $count, int $status): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is needed for the local HTTP receiver.');
        }
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/fixtures/webhook-receiver.php', (string) $count, (string) $status],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 15);
        $address = trim((string) fgets($pipes[1]));
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);
        return [$process, $pipes, $address];
    }
}
