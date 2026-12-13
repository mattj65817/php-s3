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

namespace PhpS3\Webhook;

use PhpS3\Meta\Crypto;
use PhpS3\Meta\Database;
use PhpS3\Support\Logger;

/** Leased, at-least-once queue delivery from the original php-s3 project. */
final class Worker
{
    private readonly \Closure $post;

    public function __construct(private readonly Database $db, private readonly Crypto $crypto, ?\Closure $post = null)
    {
        $this->post = $post ?? (new HttpDelivery())->post(...);
    }

    /** @return array{delivered:int, failed:int, abandoned:int} */
    public function run(int $limit = 100, ?int $now = null): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Worker limit must be between 1 and 1000.');
        }
        $counts = ['delivered' => 0, 'failed' => 0, 'abandoned' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $time = $now ?? time();
            $counts['abandoned'] += $this->db->run(
                'DELETE FROM webhook_queue WHERE first_attempt_at <= ? AND locked_until <= ?',
                [$time - 86400, $time],
            )->rowCount();
            $row = $this->db->one(
                'SELECT id FROM webhook_queue WHERE next_attempt <= ? AND locked_until <= ? AND (first_attempt_at IS NULL OR first_attempt_at > ?) ORDER BY next_attempt, id LIMIT 1',
                [$time, $time, $time - 86400],
            );
            if ($row === null) {
                break;
            }
            $token = bin2hex(random_bytes(16));
            if ($this->db->run(
                'UPDATE webhook_queue SET locked_until = ?, lock_token = ?, first_attempt_at = COALESCE(first_attempt_at, ?) WHERE id = ? AND locked_until <= ? AND next_attempt <= ?',
                [$time + 60, $token, $time, $row['id'], $time, $time],
            )->rowCount() === 0) {
                continue;
            }
            $job = $this->db->one(
                'SELECT q.*, w.url, w.token_encrypted FROM webhook_queue q JOIN webhooks w ON w.id = q.webhook_id WHERE q.id = ? AND q.lock_token = ?',
                [$row['id'], $token],
            );
            if ($job === null) {
                continue; // The webhook was deleted after claiming.
            }
            $status = 0;
            try {
                $status = ($this->post)((string) $job['url'], $this->crypto->decrypt((string) $job['token_encrypted']), (string) $job['body']);
            } catch (\Throwable) {
                // Exception text, URL and response bodies can contain secrets.
                Logger::error('webhook transport or token decryption failed', ['queue_id' => $job['id'], 'webhook_id' => $job['webhook_id']]);
            }
            if ($status >= 200 && $status < 300) {
                $this->db->run('DELETE FROM webhook_queue WHERE id = ? AND lock_token = ?', [$job['id'], $token]);
                $counts['delivered']++;
            } else {
                $attempts = (int) $job['attempts'] + 1;
                $finished = $now ?? time();
                // First retry after 5 minutes, then every 15; no attempt starts 24 hours or more after the first.
                $next = $finished + ($attempts === 1 ? 300 : 900);
                if ($next >= (int) $job['first_attempt_at'] + 86400) {
                    $this->db->run('DELETE FROM webhook_queue WHERE id = ? AND lock_token = ?', [$job['id'], $token]);
                    $counts['abandoned']++;
                    continue;
                }
                $this->db->run(
                    'UPDATE webhook_queue SET attempts = ?, next_attempt = ?, locked_until = 0, lock_token = NULL, last_status = ? WHERE id = ? AND lock_token = ?',
                    [$attempts, $next, $status, $job['id'], $token],
                );
                Logger::error('webhook delivery failed; queued for retry', ['queue_id' => $job['id'], 'status' => $status, 'attempt' => $attempts]);
                $counts['failed']++;
            }
        }
        if ($counts['abandoned'] > 0) {
            Logger::error('webhook deliveries abandoned 24 hours after the first attempt', ['count' => $counts['abandoned']]);
        }
        return $counts;
    }
}
