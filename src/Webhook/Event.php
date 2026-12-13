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

use PhpS3\Http\Request;

/** MinIO-shaped notifications from the original php-s3 project, not a MinIO server. */
final class Event
{
    public static function build(Request $request, string $name, string $bucket, string $key, string $principal, string $owner, array $object = [], array $responseHeaders = []): array
    {
        $region = (string) (php_s3_config()['region'] ?? 'us-east-1');
        $details = [
            'key' => rawurlencode($key),
            'sequencer' => strtoupper(str_pad(dechex((int) (microtime(true) * 1000000)), 16, '0', STR_PAD_LEFT) . bin2hex(random_bytes(8))),
        ];
        if ($name !== 's3:ObjectRemoved:Delete') {
            $contentType = (string) ($object['content_type'] ?? 'application/octet-stream');
            $details += [
                'size' => (int) ($object['size'] ?? 0),
                'eTag' => trim((string) ($object['etag'] ?? ''), '"'),
                'contentType' => $contentType,
                'userMetadata' => ['content-type' => $contentType],
            ];
            foreach ((array) ($object['user_metadata'] ?? []) as $k => $v) {
                $details['userMetadata']['x-amz-meta-' . $k] = $v;
            }
        }
        $elements = [
            'x-amz-id-2' => hash('sha256', $request->requestId),
            'x-amz-request-id' => $request->requestId,
        ];
        foreach ($responseHeaders as $header => $value) {
            if (strtolower($header) === 'content-length') {
                $elements['content-length'] = $value;
            }
        }
        return [
            'EventName' => $name,
            'Key' => $bucket . '/' . $key,
            'Records' => [[
                'eventVersion' => '2.0',
                'eventSource' => 'php-s3:s3',
                'awsRegion' => $region,
                'eventTime' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
                'eventName' => $name,
                'userIdentity' => ['principalId' => $principal],
                'requestParameters' => ['principalId' => $principal, 'region' => $region, 'sourceIPAddress' => $request->remoteAddr],
                'responseElements' => $elements,
                's3' => [
                    's3SchemaVersion' => '1.0',
                    'configurationId' => 'Config',
                    'bucket' => ['name' => $bucket, 'ownerIdentity' => ['principalId' => $owner], 'arn' => 'arn:aws:s3:::' . $bucket],
                    'object' => $details,
                ],
                'source' => ['host' => $request->remoteAddr, 'port' => '', 'userAgent' => $request->header('user-agent') ?? ''],
            ]],
        ];
    }
}
