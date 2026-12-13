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

use PhpS3\Admin\Views;
use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\Meta\WebhookRepository;
use PhpS3\Webhook\Event;
use PhpS3\Webhook\Worker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private Database $db;
    private Crypto $crypto;
    private WebhookRepository $hooks;

    protected function setUp(): void
    {
        $this->db = new Database(['dsn' => 'sqlite::memory:', 'username' => '', 'password' => '']);
        $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
        $this->db->pdo()->exec('
            CREATE TABLE buckets (id INTEGER PRIMARY KEY, name TEXT, owner_id INTEGER);
            INSERT INTO buckets VALUES (1, "datasets", 7), (2, "photos", 8), (3, "unselected", 7);
            CREATE TABLE webhooks (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER, url TEXT,
                token_encrypted BLOB, events TEXT, key_prefix BLOB, key_suffix BLOB, created_at TEXT);
            CREATE TABLE webhook_buckets (webhook_id INTEGER REFERENCES webhooks(id) ON DELETE CASCADE,
                bucket_id INTEGER REFERENCES buckets(id) ON DELETE CASCADE, PRIMARY KEY(webhook_id, bucket_id));
            CREATE TABLE webhook_queue (id INTEGER PRIMARY KEY AUTOINCREMENT,
                webhook_id INTEGER REFERENCES webhooks(id) ON DELETE CASCADE, body TEXT, created_at INTEGER,
                next_attempt INTEGER, attempts INTEGER DEFAULT 0, locked_until INTEGER DEFAULT 0,
                lock_token TEXT, last_status INTEGER, first_attempt_at INTEGER);
        ');
        $this->crypto = new Crypto(str_repeat('ab', 32));
        $this->hooks = new WebhookRepository($this->db, $this->crypto);
        $_SESSION = ['user_id' => 7, 'role' => 'admin', 'csrf' => 'csrf-test'];
    }

    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    private function create(array $buckets = [1], array $events = ['PUT', 'GET', 'DELETE'], string $prefix = '', string $suffix = ''): int
    {
        return $this->hooks->create(7, 'https://example.test/storage/events', 'dGVzdC10b2tlbg==', $buckets, $events, $prefix, $suffix);
    }

    private function queue(string $key = 'incoming/a.gif', string $bucket = 'datasets', string $type = 'PUT'): void
    {
        $name = match ($type) {
            'PUT' => 's3:ObjectCreated:Put',
            'GET' => 's3:ObjectAccessed:Get',
            'DELETE' => 's3:ObjectRemoved:Delete',
        };
        $this->hooks->enqueue(php_s3_test_request($type, '/' . $bucket . '/' . rawurlencode($key), ['User-Agent' => 'sample-client']), $type, $name, $bucket, $key, 'sample-key', [
            'size' => 60805, 'etag' => 'abfdaf98e03b5e65d071a5892d27871f',
            'content_type' => 'image/gif', 'user_metadata' => ['owner' => 'test'],
        ]);
    }

    public function testIndependentHooksMatchBucketsEventsAndBothLiteralFilters(): void
    {
        $first = $this->create([1, 2, 1], ['PUT'], 'incoming/', '.gif');
        $second = $this->create([1], ['GET']);
        $this->queue();
        $this->queue('incoming/other.png');
        $this->queue('elsewhere/a.gif');
        $this->queue('Incoming/a.gif');
        $this->queue('incoming/a.gif', 'unselected');
        $this->queue('incoming/a.gif', 'photos');
        $this->queue('incoming/a.gif', 'datasets', 'GET');
        $this->queue('incoming/a.gif', 'datasets', 'DELETE');

        self::assertSame([$first, $first, $second], array_map('intval', array_column($this->db->all('SELECT webhook_id FROM webhook_queue ORDER BY id'), 'webhook_id')));
        $body = json_decode($this->db->one('SELECT body FROM webhook_queue ORDER BY id LIMIT 1')['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('s3:ObjectCreated:Put', $body['EventName']);
        self::assertSame('datasets/incoming/a.gif', $body['Key']);
        self::assertSame('incoming%2Fa.gif', $body['Records'][0]['s3']['object']['key']);
        self::assertSame(60805, $body['Records'][0]['s3']['object']['size']);
        self::assertSame('test', $body['Records'][0]['s3']['object']['userMetadata']['x-amz-meta-owner']);
        self::assertStringNotContainsString('dGVzdC10b2tlbg==', json_encode($body));
    }

    public function testTokensEncryptedAndNeverSelectedOrRenderedAndDeletionCascades(): void
    {
        $id = $this->create([1, 2]);
        $encrypted = (string) $this->db->one('SELECT token_encrypted FROM webhooks WHERE id = ?', [$id])['token_encrypted'];
        self::assertNotSame('dGVzdC10b2tlbg==', $encrypted);
        self::assertSame('dGVzdC10b2tlbg==', $this->crypto->decrypt($encrypted));
        $this->queue();
        $rows = $this->hooks->allForOwner(7);
        self::assertArrayNotHasKey('token_encrypted', $rows[0]);
        self::assertSame(['datasets', 'photos'], $rows[0]['buckets']);
        $view = Views::webhooks(['id' => 7, 'username' => 'admin'], $rows, [['id' => 1, 'name' => 'datasets']], 'csrf-test');
        self::assertStringContainsString('class="danger small"', $view->body);
        self::assertStringContainsString('name="buckets[]" multiple required', $view->body);
        self::assertStringContainsString('name="events[]"', $view->body);
        self::assertStringContainsString('name="_csrf" value="csrf-test"', $view->body);
        self::assertStringNotContainsString('dGVzdC10b2tlbg==', $view->body);
        self::assertFalse($this->hooks->delete($id, 8));
        self::assertTrue($this->hooks->delete($id, 7));
        self::assertSame([], $this->db->all('SELECT * FROM webhook_queue'));
        self::assertSame([], $this->db->all('SELECT * FROM webhook_buckets'));
    }

    public function testWorkerRetriesAfterFiveThenEveryFifteenMinutesUntil24HoursAfterFirstAttempt(): void
    {
        $this->create();
        $this->queue();
        // The 24-hour window starts at the first attempt, even if the worker first runs much later.
        $first = (int) $this->db->one('SELECT created_at FROM webhook_queue')['created_at'] + 2 * 86400;
        $requests = [];
        $worker = new Worker($this->db, $this->crypto, function (string $url, string $token, string $body) use (&$requests): int {
            $requests[] = [$url, $token, $body];
            return 503;
        });
        $now = $first;
        $times = [];
        while (true) {
            if ($times !== []) {
                self::assertSame(['delivered' => 0, 'failed' => 0, 'abandoned' => 0], $worker->run(100, $now - 1));
            }
            $times[] = $now;
            $result = $worker->run(100, $now);
            $row = $this->db->one('SELECT * FROM webhook_queue');
            if ($row === null) {
                self::assertSame(['delivered' => 0, 'failed' => 0, 'abandoned' => 1], $result);
                break;
            }
            self::assertSame(1, $result['failed']);
            self::assertSame($first, (int) $row['first_attempt_at']);
            $now = (int) $row['next_attempt'];
        }
        self::assertSame($first + 300, $times[1]);
        self::assertSame($first + 1200, $times[2]);
        self::assertSame($first + 85800, end($times));
        self::assertCount(97, $requests);
        self::assertSame($requests[0], $requests[96]);
        self::assertSame('dGVzdC10b2tlbg==', $requests[0][1]);
    }

    public function testLeftoverEventIsDiscardedWithoutAttempt24HoursAfterFirstAttempt(): void
    {
        $this->create();
        $this->queue();
        $start = (int) $this->db->one('SELECT created_at FROM webhook_queue')['created_at'];
        $this->db->run('UPDATE webhook_queue SET first_attempt_at = ?, next_attempt = ?', [$start, $start + 86400]);
        $worker = new Worker($this->db, $this->crypto, static fn (): int => self::fail('No attempt may start after 24 hours.'));
        self::assertSame(['delivered' => 0, 'failed' => 0, 'abandoned' => 1], $worker->run(100, $start + 86400));
        self::assertSame([], $this->db->all('SELECT * FROM webhook_queue'));
    }

    public function testSuccessAfterFailureAcknowledgesAndConcurrentWorkersRespectLease(): void
    {
        $this->create();
        $this->queue();
        $start = (int) $this->db->one('SELECT created_at FROM webhook_queue')['created_at'];
        $second = new Worker($this->db, $this->crypto, static fn (): int => 202);
        $first = new Worker($this->db, $this->crypto, function () use ($second, $start): int {
            self::assertSame(0, $second->run(100, $start)['delivered']);
            return 401;
        });
        self::assertSame(1, $first->run(100, $start)['failed']);
        self::assertSame(1, $second->run(100, $start + 300)['delivered']);
        self::assertSame([], $this->db->all('SELECT * FROM webhook_queue'));
    }

    public function testTransportExceptionAndCorruptTokenAreRetriedWithoutDiscardingEvents(): void
    {
        $this->create();
        $this->queue();
        $start = (int) $this->db->one('SELECT created_at FROM webhook_queue')['created_at'];
        $worker = new Worker($this->db, $this->crypto, static function (): int {
            throw new \RuntimeException('sensitive exception content');
        });
        self::assertSame(1, $worker->run(100, $start)['failed']);
        $this->db->run('UPDATE webhooks SET token_encrypted = ?', ['invalid']);
        $called = false;
        $worker = new Worker($this->db, $this->crypto, static function () use (&$called): int {
            $called = true;
            return 202;
        });
        self::assertSame(1, $worker->run(100, $start + 300)['failed']);
        self::assertFalse($called);
        self::assertSame(2, (int) $this->db->one('SELECT attempts FROM webhook_queue')['attempts']);
    }

    public function testExpiredCrashLeaseCanBeRecovered(): void
    {
        $this->create();
        $this->queue();
        $start = (int) $this->db->one('SELECT created_at FROM webhook_queue')['created_at'];
        $this->db->run('UPDATE webhook_queue SET locked_until = ?, lock_token = ?', [$start + 60, str_repeat('a', 32)]);
        $worker = new Worker($this->db, $this->crypto, static fn (): int => 204);
        self::assertSame(0, $worker->run(100, $start + 59)['delivered']);
        self::assertSame(1, $worker->run(100, $start + 60)['delivered']);
    }

    public function testMinioEnvelopeEncodesKeysAndDeleteOmitsObjectMetadata(): void
    {
        $request = php_s3_test_request('GET', '/datasets/key');
        $event = Event::build($request, 's3:ObjectAccessed:Get', 'datasets', 'incoming/a +%é.gif', 'admin', 'admin', [
            'size' => 10, 'etag' => 'abcd', 'content_type' => 'image/gif',
        ], ['Content-Length' => '2']);
        self::assertSame('datasets/incoming/a +%é.gif', $event['Key']);
        self::assertSame('incoming%2Fa%20%2B%25%C3%A9.gif', $event['Records'][0]['s3']['object']['key']);
        self::assertSame('s3:ObjectAccessed:Get', $event['Records'][0]['eventName']);
        self::assertSame('2', $event['Records'][0]['responseElements']['content-length']);
        self::assertSame('arn:aws:s3:::datasets', $event['Records'][0]['s3']['bucket']['arn']);
        $deleted = Event::build($request, 's3:ObjectRemoved:Delete', 'datasets', 'key', 'admin', 'admin', ['size' => 10]);
        self::assertArrayNotHasKey('size', $deleted['Records'][0]['s3']['object']);
        self::assertArrayNotHasKey('eTag', $deleted['Records'][0]['s3']['object']);
    }

    public function testByteKeysStayIntactInEncodedRecordEvenIfNotUtf8(): void
    {
        $this->create();
        $this->queue("incoming/\xff.gif");
        $body = json_decode($this->db->one('SELECT body FROM webhook_queue')['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('incoming%2F%FF.gif', $body['Records'][0]['s3']['object']['key']);
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfigurationWithoutPersistingIt(string $url, string $token, array $buckets, array $events, string $prefix): void
    {
        try {
            $this->hooks->create(7, $url, $token, $buckets, $events, $prefix);
            self::fail('Expected invalid configuration to be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->db->all('SELECT * FROM webhooks'));
        }
    }

    public static function invalidConfigurations(): array
    {
        return [
            ['file:///tmp/file', 'token', [1], ['PUT'], ''],
            ['https://user:pass@example.test/hook', 'token', [1], ['PUT'], ''],
            ["https://example.test/\r\nInjected: true", 'token', [1], ['PUT'], ''],
            ['https://example.test/#fragment', 'token', [1], ['PUT'], ''],
            ['https://example.test/', "token\r\nX-Leak: yes", [1], ['PUT'], ''],
            ['https://example.test/', '', [1], ['PUT'], ''],
            ['https://example.test/', 'token', [], ['PUT'], ''],
            ['https://example.test/', 'token', [999], ['PUT'], ''],
            ['https://example.test/', 'token', [1], [], ''],
            ['https://example.test/', 'token', [1], ['HEAD'], ''],
            ['https://example.test/', 'token', [1], ['PUT'], str_repeat('a', 1025)],
        ];
    }
}
