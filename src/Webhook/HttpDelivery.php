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

use PhpS3\Meta\WebhookRepository;

/** Dependency-free HTTP POST transport from the original php-s3 project. */
final class HttpDelivery
{
    public function post(string $url, string $token, string $body): int
    {
        WebhookRepository::validateUrl($url);
        if (!preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token)) {
            throw new \RuntimeException('Invalid stored webhook bearer token.');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'protocol_version' => 1.1,
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $token
                    . "\r\nUser-Agent: php-s3/" . PHPS3_VERSION . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n",
                'content' => $body,
                'timeout' => 10,
                'ignore_errors' => true,
                // Never forward the bearer token to a redirect target.
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $http_response_header = [];
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            return 0;
        }
        fclose($stream); // Only the status matters; do not buffer response bodies.
        $status = 0;
        foreach ($http_response_header as $header) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        return $status;
    }
}
