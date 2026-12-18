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

namespace PhpS3\Tests\Functional;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use PHPUnit\Framework\TestCase;

/**
 * Bucket CORS end to end against a running php-s3, through the official
 * AWS SDK for PHP plus raw HTTP for what a browser sends unsigned (the
 * OPTIONS preflight and the Origin header).
 *
 * Skipped unless PHP_S3_ENDPOINT, PHP_S3_ACCESS_KEY_ID and
 * PHP_S3_SECRET_ACCESS_KEY are set (the same variables as
 * scripts/s3-smoke.php). PHP_S3_OTHER_ACCESS_KEY_ID and
 * PHP_S3_OTHER_SECRET_ACCESS_KEY, a key of a different account, add the
 * owner-only check.
 */
final class BucketCorsTest extends TestCase
{
    private const ORIGIN = 'http://localhost:5173';

    private ?S3Client $client = null;
    private string $endpoint = '';
    private string $bucket = '';

    protected function setUp(): void
    {
        $this->endpoint = rtrim((string) getenv('PHP_S3_ENDPOINT'), '/');
        $key = (string) getenv('PHP_S3_ACCESS_KEY_ID');
        $secret = (string) getenv('PHP_S3_SECRET_ACCESS_KEY');
        if ($this->endpoint === '' || $key === '' || $secret === '') {
            self::markTestSkipped('Set PHP_S3_ENDPOINT, PHP_S3_ACCESS_KEY_ID and PHP_S3_SECRET_ACCESS_KEY to run against a live server.');
        }
        if (!class_exists(S3Client::class) || !function_exists('curl_init')) {
            self::markTestSkipped('Needs aws/aws-sdk-php (composer install) and ext-curl.');
        }

        $this->client = $this->client($key, $secret);
        $this->bucket = 'php-s3-cors-' . bin2hex(random_bytes(6));
        $this->client->createBucket(['Bucket' => $this->bucket]);
    }

    protected function tearDown(): void
    {
        if ($this->client === null || $this->bucket === '') {
            return;
        }
        try {
            foreach ($this->client->listObjectsV2(['Bucket' => $this->bucket])['Contents'] ?? [] as $object) {
                $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $object['Key']]);
            }
            $this->client->deleteBucket(['Bucket' => $this->bucket]);
        } catch (AwsException) {
            // best effort
        }
    }

    public function testBrowserUploadFlow(): void
    {
        $s3 = $this->client;
        self::assertNotNull($s3);

        // No configuration yet.
        self::assertSame('NoSuchCORSConfiguration', $this->awsErrorCode(fn () => $s3->getBucketCors(['Bucket' => $this->bucket])));
        $refused = $this->preflight('photo.bin', self::ORIGIN, 'PUT', 'content-type');
        self::assertSame(403, $refused['status']);
        self::assertStringContainsString('CORS is not enabled for this bucket', $refused['body']);

        // put-bucket-cors
        $s3->putBucketCors([
            'Bucket' => $this->bucket,
            'CORSConfiguration' => ['CORSRules' => [[
                'ID' => 'browser-uploads',
                'AllowedOrigins' => [self::ORIGIN],
                'AllowedMethods' => ['PUT', 'GET', 'HEAD'],
                'AllowedHeaders' => ['*'],
                'ExposeHeaders' => ['ETag'],
                'MaxAgeSeconds' => 3000,
            ]]],
        ]);
        $rules = $s3->getBucketCors(['Bucket' => $this->bucket])['CORSRules'];
        self::assertSame('browser-uploads', $rules[0]['ID']);
        self::assertSame(['PUT', 'GET', 'HEAD'], $rules[0]['AllowedMethods']);
        self::assertSame(3000, $rules[0]['MaxAgeSeconds']);

        // A preflight that passes.
        $ok = $this->preflight('photo.bin', self::ORIGIN, 'PUT', 'content-type');
        self::assertSame(200, $ok['status']);
        self::assertSame(self::ORIGIN, $ok['headers']['access-control-allow-origin']);
        self::assertSame('PUT, GET, HEAD', $ok['headers']['access-control-allow-methods']);
        self::assertSame('content-type', $ok['headers']['access-control-allow-headers']);
        self::assertSame('ETag', $ok['headers']['access-control-expose-headers']);
        self::assertSame('3000', $ok['headers']['access-control-max-age']);
        self::assertSame('Origin, Access-Control-Request-Headers, Access-Control-Request-Method', $ok['headers']['vary']);

        // One that fails on origin, one on method.
        foreach ([['https://evil.test', 'PUT'], [self::ORIGIN, 'DELETE']] as [$origin, $method]) {
            $no = $this->preflight('photo.bin', $origin, $method, null);
            self::assertSame(403, $no['status'], "{$origin} {$method}");
            self::assertStringContainsString('<Code>AccessForbidden</Code>', $no['body']);
            self::assertStringContainsString('CORSResponse: This CORS request is not allowed', $no['body']);
            self::assertArrayNotHasKey('access-control-allow-origin', $no['headers']);
        }

        // A presigned PUT with Origin gets the headers, ETag exposed.
        $body = random_bytes(2048);
        $put = $this->http('PUT', $this->presign('PutObject', 'photo.bin'), ['Origin: ' . self::ORIGIN, 'Content-Type: application/octet-stream'], $body);
        self::assertSame(200, $put['status']);
        self::assertSame(self::ORIGIN, $put['headers']['access-control-allow-origin']);
        self::assertSame('ETag', $put['headers']['access-control-expose-headers']);
        self::assertSame('Origin', $put['headers']['vary']);
        self::assertSame('"' . md5($body) . '"', $put['headers']['etag']);

        // A presigned GET with Origin reads the same bytes.
        $get = $this->http('GET', $this->presign('GetObject', 'photo.bin'), ['Origin: ' . self::ORIGIN]);
        self::assertSame(200, $get['status']);
        self::assertSame($body, $get['body']);
        self::assertSame(self::ORIGIN, $get['headers']['access-control-allow-origin']);

        // Errors carry the headers too; an unlisted origin gets none and is not failed.
        $missing = $this->http('GET', $this->presign('GetObject', 'absent.bin'), ['Origin: ' . self::ORIGIN]);
        self::assertSame(404, $missing['status']);
        self::assertSame(self::ORIGIN, $missing['headers']['access-control-allow-origin']);
        $other = $this->http('GET', $this->presign('GetObject', 'photo.bin'), ['Origin: https://evil.test']);
        self::assertSame(200, $other['status']);
        self::assertArrayNotHasKey('access-control-allow-origin', $other['headers']);

        // delete-bucket-cors
        $s3->deleteBucketCors(['Bucket' => $this->bucket]);
        self::assertSame('NoSuchCORSConfiguration', $this->awsErrorCode(fn () => $s3->getBucketCors(['Bucket' => $this->bucket])));
        self::assertSame(403, $this->preflight('photo.bin', self::ORIGIN, 'PUT', null)['status']);
    }

    public function testOnlyTheOwnerManagesCors(): void
    {
        $key = (string) getenv('PHP_S3_OTHER_ACCESS_KEY_ID');
        $secret = (string) getenv('PHP_S3_OTHER_SECRET_ACCESS_KEY');
        if ($key === '' || $secret === '') {
            self::markTestSkipped('Set PHP_S3_OTHER_ACCESS_KEY_ID and PHP_S3_OTHER_SECRET_ACCESS_KEY (a key of another account).');
        }
        $other = $this->client($key, $secret);
        $config = ['CORSRules' => [['AllowedOrigins' => ['*'], 'AllowedMethods' => ['GET']]]];

        self::assertSame('AccessDenied', $this->awsErrorCode(fn () => $other->putBucketCors(['Bucket' => $this->bucket, 'CORSConfiguration' => $config])));
        self::assertSame('AccessDenied', $this->awsErrorCode(fn () => $other->getBucketCors(['Bucket' => $this->bucket])));
        self::assertSame('AccessDenied', $this->awsErrorCode(fn () => $other->deleteBucketCors(['Bucket' => $this->bucket])));
        self::assertSame('NoSuchCORSConfiguration', $this->awsErrorCode(fn () => $this->client?->getBucketCors(['Bucket' => $this->bucket])));
    }

    /* --------------------------------------------------------- helpers */

    private function client(string $key, string $secret): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => getenv('PHP_S3_REGION') ?: 'us-east-1',
            'endpoint' => $this->endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $key, 'secret' => $secret],
        ]);
    }

    private function presign(string $operation, string $key): string
    {
        $s3 = $this->client;
        self::assertNotNull($s3);

        return (string) $s3->createPresignedRequest(
            $s3->getCommand($operation, ['Bucket' => $this->bucket, 'Key' => $key]),
            '+10 minutes',
        )->getUri();
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function preflight(string $key, string $origin, string $method, ?string $requestHeaders): array
    {
        $headers = ['Origin: ' . $origin, 'Access-Control-Request-Method: ' . $method];
        if ($requestHeaders !== null) {
            $headers[] = 'Access-Control-Request-Headers: ' . $requestHeaders;
        }

        return $this->http('OPTIONS', $this->endpoint . '/' . $this->bucket . '/' . $key, $headers);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $parsed = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$parsed): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $parsed = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $parsed[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'headers' => $parsed, 'body' => is_string($responseBody) ? $responseBody : ''];
    }

    private function awsErrorCode(callable $call): ?string
    {
        try {
            $call();
        } catch (AwsException $e) {
            return $e->getAwsErrorCode();
        }

        return null;
    }
}
