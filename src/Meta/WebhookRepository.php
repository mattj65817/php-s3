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

namespace PhpS3\Meta;

use PhpS3\Http\Request;
use PhpS3\Webhook\Event;

/** Webhook configuration and durable event queue, from the original php-s3 project. */
final class WebhookRepository
{
    public function __construct(private readonly Database $db, private readonly Crypto $crypto)
    {
    }

    public static function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false || !is_array($parts)
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('Enter an HTTP or HTTPS URL without credentials or a fragment.');
        }
    }

    /** @param list<int> $bucketIds @param list<string> $events */
    public function create(int $ownerId, string $url, string $token, array $bucketIds, array $events, string $prefix = '', string $suffix = ''): int
    {
        self::validateUrl($url);
        if (strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token)) {
            throw new \InvalidArgumentException('Enter a bearer token of at most 4096 bytes with no spaces or control characters.');
        }
        if ($events === [] || array_diff($events, ['PUT', 'GET', 'DELETE']) !== []) {
            throw new \InvalidArgumentException('Select one or more event types: PUT, GET, DELETE.');
        }
        if ($bucketIds === [] || strlen($prefix) > 1024 || strlen($suffix) > 1024) {
            throw new \InvalidArgumentException('Select at least one bucket; prefix and suffix must each be at most 1024 bytes.');
        }
        $encrypted = $this->crypto->encrypt($token);
        return $this->db->transaction(function () use ($ownerId, $url, $encrypted, $bucketIds, $events, $prefix, $suffix): int {
            foreach (array_unique($bucketIds) as $id) {
                if ($id <= 0 || $this->db->one('SELECT id FROM buckets WHERE id = ?', [$id]) === null) {
                    throw new \InvalidArgumentException('One of the selected buckets no longer exists.');
                }
            }
            $id = $this->db->insert(
                'INSERT INTO webhooks (owner_id, url, token_encrypted, events, key_prefix, key_suffix, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$ownerId, $url, $encrypted, implode(',', array_unique($events)), $prefix, $suffix, gmdate('Y-m-d H:i:s')],
            );
            foreach (array_unique($bucketIds) as $bucketId) {
                $this->db->run('INSERT INTO webhook_buckets (webhook_id, bucket_id) VALUES (?, ?)', [$id, $bucketId]);
            }
            return $id;
        });
    }

    /** Tokens are never selected for display. @return list<array<string, mixed>> */
    public function allForOwner(int $ownerId): array
    {
        $rows = $this->db->all(
            'SELECT id, url, events, key_prefix, key_suffix, created_at FROM webhooks WHERE owner_id = ? ORDER BY id DESC',
            [$ownerId],
        );
        foreach ($rows as &$row) {
            $row['buckets'] = array_column($this->db->all(
                'SELECT b.name FROM buckets b JOIN webhook_buckets wb ON wb.bucket_id = b.id WHERE wb.webhook_id = ? ORDER BY b.name',
                [$row['id']],
            ), 'name');
            $row['pending'] = (int) ($this->db->one('SELECT COUNT(*) AS n FROM webhook_queue WHERE webhook_id = ?', [$row['id']])['n'] ?? 0);
        }
        return $rows;
    }

    public function delete(int $id, int $ownerId): bool
    {
        return $this->db->run('DELETE FROM webhooks WHERE id = ? AND owner_id = ?', [$id, $ownerId])->rowCount() > 0;
    }

    /** @param array<string, mixed> $object */
    public function enqueue(Request $request, string $type, string $eventName, string $bucket, string $key, string $principal, array $object = [], array $responseHeaders = []): void
    {
        $stmt = $this->db->run(
            'SELECT w.id, w.events, w.key_prefix, w.key_suffix, b.owner_id
             FROM webhooks w JOIN webhook_buckets wb ON wb.webhook_id = w.id
             JOIN buckets b ON b.id = wb.bucket_id WHERE b.name = ?',
            [$bucket],
        );
        $body = null;
        $now = time();
        while (($hook = $stmt->fetch()) !== false) {
            if (!in_array($type, explode(',', (string) $hook['events']), true)
                || !str_starts_with($key, (string) $hook['key_prefix'])
                || !str_ends_with($key, (string) $hook['key_suffix'])
            ) {
                continue;
            }
            $body ??= json_encode(Event::build($request, $eventName, $bucket, $key, $principal, (string) $hook['owner_id'], $object, $responseHeaders), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->db->run(
                'INSERT INTO webhook_queue (webhook_id, body, created_at, next_attempt) VALUES (?, ?, ?, ?)',
                [$hook['id'], $body, $now, $now],
            );
        }
    }
}
