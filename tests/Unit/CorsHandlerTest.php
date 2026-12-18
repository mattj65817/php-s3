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

use PhpS3\Auth\AuthContext;
use PhpS3\Http\Request;
use PhpS3\Http\Response;
use PhpS3\Meta\BucketRepository;
use PhpS3\Meta\Database;
use PhpS3\S3\Exception\S3Exception;
use PhpS3\S3\Handlers\CorsHandler;
use PhpS3\S3\S3Operation;
use PHPUnit\Framework\TestCase;

/**
 * GetBucketCors / PutBucketCors / DeleteBucketCors, the OPTIONS preflight,
 * and CORS headers on actual responses.
 */
final class CorsHandlerTest extends TestCase
{
    private const CONFIG = '<CORSConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<CORSRule><ID>browser-upload</ID><AllowedHeader>*</AllowedHeader>'
        . '<AllowedMethod>PUT</AllowedMethod><AllowedMethod>GET</AllowedMethod><AllowedMethod>HEAD</AllowedMethod>'
        . '<AllowedOrigin>https://app.example.com</AllowedOrigin>'
        . '<ExposeHeader>ETag</ExposeHeader><MaxAgeSeconds>3000</MaxAgeSeconds></CORSRule>'
        . '<CORSRule><AllowedMethod>GET</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule>'
        . '</CORSConfiguration>';

    private Database $db;
    private BucketRepository $buckets;
    private CorsHandler $handler;
    private string $dbFile;

    protected function setUp(): void
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'php_s3_cors_') . '.sqlite';
        $this->db = new Database(['dsn' => 'sqlite:' . $this->dbFile, 'username' => '', 'password' => '']);
        $this->db->pdo()->exec(
            'CREATE TABLE buckets (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT UNIQUE NOT NULL,
                owner_id   INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                cors_json  TEXT NULL
            )',
        );
        $this->db->run('INSERT INTO buckets (name, owner_id, created_at) VALUES (?, 1, datetime("now"))', ['photos']);

        $this->buckets = new BucketRepository($this->db);
        $this->handler = new CorsHandler($this->buckets);
    }

    protected function tearDown(): void
    {
        @unlink($this->dbFile);
    }

    /* ---------------------------------------------- bucket subresource */

    public function testGetWithoutConfigurationIsNoSuchCorsConfiguration(): void
    {
        try {
            $this->handler->handle(php_s3_test_request('GET', '/photos?cors'), $this->auth(), 'photos', S3Operation::BucketCorsGet);
            self::fail('Expected NoSuchCORSConfiguration');
        } catch (S3Exception $e) {
            self::assertSame('NoSuchCORSConfiguration', $e->errorCode);
            self::assertSame(404, $e->status);
            self::assertSame(['BucketName' => 'photos'], $e->extraXml);
        }
    }

    public function testPutThenGetThenDelete(): void
    {
        $put = $this->put(self::CONFIG);
        self::assertSame(200, $put->status);
        self::assertSame('', $put->body);

        $get = $this->handler->handle(php_s3_test_request('GET', '/photos?cors'), $this->auth(), 'photos', S3Operation::BucketCorsGet);
        self::assertSame(200, $get->status);
        self::assertSame('application/xml', $get->headers['Content-Type']);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($get->body));
        self::assertSame('CORSConfiguration', $doc->documentElement?->localName);
        self::assertSame(2, $doc->getElementsByTagName('CORSRule')->length);
        self::assertSame('browser-upload', $doc->getElementsByTagName('ID')->item(0)?->textContent);
        self::assertSame(3, $doc->getElementsByTagName('CORSRule')->item(0)?->getElementsByTagName('AllowedMethod')->length);

        $delete = $this->handler->handle(php_s3_test_request('DELETE', '/photos?cors'), $this->auth(), 'photos', S3Operation::BucketCorsDelete);
        self::assertSame(204, $delete->status);
        self::assertNull($this->buckets->findCors('photos'));

        // DeleteBucketCors is idempotent, as on S3.
        $again = $this->handler->handle(php_s3_test_request('DELETE', '/photos?cors'), $this->auth(), 'photos', S3Operation::BucketCorsDelete);
        self::assertSame(204, $again->status);
    }

    public function testPutReplacesThePreviousConfiguration(): void
    {
        $this->put(self::CONFIG);
        $this->put('<CORSConfiguration><CORSRule><AllowedMethod>HEAD</AllowedMethod><AllowedOrigin>https://b.test</AllowedOrigin></CORSRule></CORSConfiguration>');

        $config = $this->buckets->findCors('photos');
        self::assertNotNull($config);
        self::assertCount(1, $config->rules);
        self::assertSame(['https://b.test'], $config->rules[0]->allowedOrigins);
    }

    public function testPutAcceptsMatchingContentMd5(): void
    {
        $response = $this->put(self::CONFIG, ['content-md5' => base64_encode(md5(self::CONFIG, true))]);
        self::assertSame(200, $response->status);
    }

    public function testPutRejectsWrongContentMd5(): void
    {
        $this->expectS3Error('BadDigest', fn () => $this->put(self::CONFIG, ['content-md5' => base64_encode(md5('other', true))]));
        self::assertNull($this->buckets->findCors('photos'));
    }

    public function testPutRejectsWrongPayloadHash(): void
    {
        $this->expectS3Error('XAmzContentSHA256Mismatch', fn () => $this->put(self::CONFIG, [], hash('sha256', 'other')));
    }

    public function testPutAcceptsMatchingPayloadHash(): void
    {
        self::assertSame(200, $this->put(self::CONFIG, [], hash('sha256', self::CONFIG))->status);
    }

    public function testPutRejectsMalformedXmlAndKeepsTheOldConfiguration(): void
    {
        $this->put(self::CONFIG);
        $this->expectS3Error('MalformedXML', fn () => $this->put('<CORSConfiguration><CORSRule>'));
        self::assertCount(2, $this->buckets->findCors('photos')?->rules ?? []);
    }

    public function testMissingBucketIsNoSuchBucket(): void
    {
        $this->expectS3Error('NoSuchBucket', fn () => $this->handler->handle(
            php_s3_test_request('GET', '/absent?cors'),
            $this->auth(),
            'absent',
            S3Operation::BucketCorsGet,
        ));
    }

    /* --------------------------------------------------------- preflight */

    public function testPreflightThatMatchesAnswers200WithTheRule(): void
    {
        $this->put(self::CONFIG);

        $response = $this->handler->preflight(php_s3_test_request('OPTIONS', '/photos/a.jpg?X-Amz-Signature=x', [
            'origin' => 'https://app.example.com',
            'access-control-request-method' => 'PUT',
            'access-control-request-headers' => 'Content-Type, X-Amz-Meta-Owner',
        ]), 'photos', 'a.jpg');

        self::assertSame(200, $response->status);
        self::assertSame('', $response->body);
        self::assertSame('https://app.example.com', $response->headers['Access-Control-Allow-Origin']);
        self::assertSame('true', $response->headers['Access-Control-Allow-Credentials']);
        self::assertSame('PUT, GET, HEAD', $response->headers['Access-Control-Allow-Methods']);
        self::assertSame('content-type, x-amz-meta-owner', $response->headers['Access-Control-Allow-Headers']);
        self::assertSame('ETag', $response->headers['Access-Control-Expose-Headers']);
        self::assertSame('3000', $response->headers['Access-Control-Max-Age']);
        self::assertSame('Origin, Access-Control-Request-Headers, Access-Control-Request-Method', $response->headers['Vary']);
    }

    public function testPreflightAgainstWildcardRuleAnswersStarWithoutCredentials(): void
    {
        $this->put(self::CONFIG);

        $response = $this->handler->preflight(php_s3_test_request('OPTIONS', '/photos', [
            'origin' => 'https://elsewhere.test',
            'access-control-request-method' => 'GET',
        ]), 'photos', null);

        self::assertSame('*', $response->headers['Access-Control-Allow-Origin']);
        self::assertArrayNotHasKey('Access-Control-Allow-Credentials', $response->headers);
        self::assertArrayNotHasKey('Access-Control-Allow-Headers', $response->headers);
        self::assertArrayNotHasKey('Access-Control-Expose-Headers', $response->headers);
        self::assertArrayNotHasKey('Access-Control-Max-Age', $response->headers);
    }

    public function testPreflightFailsOnOrigin(): void
    {
        $this->put(self::CONFIG);
        $e = $this->preflightError('https://evil.test', 'PUT', null, 'a.jpg');
        self::assertSame('AccessForbidden', $e->errorCode);
        self::assertSame(403, $e->status);
        self::assertStringStartsWith('CORSResponse: This CORS request is not allowed.', $e->awsMessage);
        self::assertSame(['Method' => 'PUT', 'ResourceType' => 'OBJECT'], $e->extraXml);
    }

    public function testPreflightFailsOnMethod(): void
    {
        $this->put(self::CONFIG);
        $e = $this->preflightError('https://app.example.com', 'DELETE', null, null);
        self::assertSame('AccessForbidden', $e->errorCode);
        self::assertSame(['Method' => 'DELETE', 'ResourceType' => 'BUCKET'], $e->extraXml);
    }

    public function testPreflightFailsOnHeader(): void
    {
        $this->put('<CORSConfiguration><CORSRule><AllowedHeader>content-type</AllowedHeader><AllowedMethod>PUT</AllowedMethod>'
            . '<AllowedOrigin>https://app.example.com</AllowedOrigin></CORSRule></CORSConfiguration>');
        $e = $this->preflightError('https://app.example.com', 'PUT', 'content-type, x-custom', 'a.jpg');
        self::assertSame('AccessForbidden', $e->errorCode);
    }

    public function testPreflightRejectsNonTokenHeaderEvenUnderWildcard(): void
    {
        $this->put(self::CONFIG);
        $e = $this->preflightError('https://app.example.com', 'PUT', 'content-type, bad header', 'a.jpg');
        self::assertSame('AccessForbidden', $e->errorCode);
    }

    public function testPreflightWithoutConfigurationIsForbidden(): void
    {
        $e = $this->preflightError('https://app.example.com', 'PUT', null, 'a.jpg');
        self::assertSame('AccessForbidden', $e->errorCode);
        self::assertSame(403, $e->status);
        self::assertSame('CORSResponse: CORS is not enabled for this bucket.', $e->awsMessage);
    }

    public function testPreflightToMissingOrInvalidBucketIsForbidden(): void
    {
        foreach (['absent', 'Not_A_Bucket'] as $bucket) {
            try {
                $this->handler->preflight(php_s3_test_request('OPTIONS', '/' . $bucket, [
                    'origin' => 'https://app.example.com',
                    'access-control-request-method' => 'GET',
                ]), $bucket, null);
                self::fail('Expected AccessForbidden for ' . $bucket);
            } catch (S3Exception $e) {
                self::assertSame('AccessForbidden', $e->errorCode, $bucket);
            }
        }
    }

    public function testPreflightNeedsOriginAndRequestMethod(): void
    {
        $this->put(self::CONFIG);

        $this->expectS3Error('BadRequest', fn () => $this->handler->preflight(
            php_s3_test_request('OPTIONS', '/photos/a', ['access-control-request-method' => 'GET']),
            'photos',
            'a',
        ));
        $this->expectS3Error('BadRequest', fn () => $this->handler->preflight(
            php_s3_test_request('OPTIONS', '/photos/a', ['origin' => 'https://app.example.com']),
            'photos',
            'a',
        ));
    }

    /* ---------------------------------------------- actual responses */

    public function testMatchingActualResponseGetsCorsHeaders(): void
    {
        $this->put(self::CONFIG);
        $request = php_s3_test_request('PUT', '/photos/a.jpg?X-Amz-Signature=x', ['origin' => 'https://app.example.com']);
        $response = $this->handler->decorate($request, Response::make(200, '', ['ETag' => '"abc"']), 'photos');

        self::assertSame('https://app.example.com', $response->headers['Access-Control-Allow-Origin']);
        self::assertSame('true', $response->headers['Access-Control-Allow-Credentials']);
        self::assertSame('ETag', $response->headers['Access-Control-Expose-Headers']);
        self::assertSame('Origin', $response->headers['Vary']);
        self::assertSame('"abc"', $response->headers['ETag']);
        self::assertArrayNotHasKey('Access-Control-Allow-Methods', $response->headers);
    }

    public function testErrorResponsesGetCorsHeadersToo(): void
    {
        $this->put(self::CONFIG);
        $request = php_s3_test_request('GET', '/photos/missing', ['origin' => 'https://app.example.com']);
        $error = Response::xml(404, 'NoSuchKey', 'The specified key does not exist.', 'req');
        $response = $this->handler->decorate($request, $error, 'photos');

        self::assertSame(404, $response->status);
        self::assertSame('https://app.example.com', $response->headers['Access-Control-Allow-Origin']);
    }

    public function testVaryIsMergedNotReplaced(): void
    {
        $this->put(self::CONFIG);
        $request = php_s3_test_request('GET', '/photos/a', ['origin' => 'https://app.example.com']);

        $merged = $this->handler->decorate($request, Response::make(200, '', ['Vary' => 'Accept-Encoding']), 'photos');
        self::assertSame('Accept-Encoding, Origin', $merged->headers['Vary']);

        $kept = $this->handler->decorate($request, Response::make(200, '', ['Vary' => 'origin']), 'photos');
        self::assertSame('origin', $kept->headers['Vary']);
    }

    public function testNoMatchLeavesTheResponseUntouched(): void
    {
        $this->put(self::CONFIG);
        $original = Response::make(200, 'body', ['ETag' => '"abc"']);

        $cases = [
            'no Origin' => php_s3_test_request('GET', '/photos/a'),
            'origin not allowed for PUT' => php_s3_test_request('PUT', '/photos/a', ['origin' => 'https://evil.test']),
            'method not in any rule' => php_s3_test_request('DELETE', '/photos/a', ['origin' => 'https://app.example.com']),
            'OPTIONS is never decorated' => php_s3_test_request('OPTIONS', '/photos/a', ['origin' => 'https://app.example.com']),
        ];
        foreach ($cases as $name => $request) {
            self::assertSame($original, $this->handler->decorate($request, $original, 'photos'), $name);
        }

        $noConfig = php_s3_test_request('GET', '/other/a', ['origin' => 'https://app.example.com']);
        self::assertSame($original, $this->handler->decorate($noConfig, $original, 'other'));
    }

    public function testMetadataFailureNeverFailsTheRequest(): void
    {
        $broken = new CorsHandler(new BucketRepository(new Database(['dsn' => 'sqlite::memory:', 'username' => '', 'password' => ''])));
        $original = Response::make(200);
        $request = php_s3_test_request('GET', '/photos/a', ['origin' => 'https://app.example.com']);

        self::assertSame($original, $broken->decorate($request, $original, 'photos'));
    }

    /* --------------------------------------------------------- helpers */

    /** @param array<string, string> $headers */
    private function put(string $xml, array $headers = [], string $payloadHash = 'UNSIGNED-PAYLOAD'): Response
    {
        $request = php_s3_test_request('PUT', '/photos?cors', $headers + ['content-length' => (string) strlen($xml)]);
        $body = fopen('php://memory', 'w+b');
        fwrite($body, $xml);
        rewind($body);
        (new \ReflectionProperty(Request::class, 'bodyStream'))->setValue($request, $body);

        return $this->handler->handle($request, $this->auth($payloadHash), 'photos', S3Operation::BucketCorsPut);
    }

    private function preflightError(string $origin, string $method, ?string $headers, ?string $key): S3Exception
    {
        $h = ['origin' => $origin, 'access-control-request-method' => $method];
        if ($headers !== null) {
            $h['access-control-request-headers'] = $headers;
        }
        try {
            $this->handler->preflight(php_s3_test_request('OPTIONS', '/photos' . ($key === null ? '' : '/' . $key), $h), 'photos', $key);
        } catch (S3Exception $e) {
            return $e;
        }
        self::fail('Expected the preflight to be refused');
    }

    private function expectS3Error(string $code, callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected ' . $code);
        } catch (S3Exception $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    private function auth(string $payloadHash = 'UNSIGNED-PAYLOAD'): AuthContext
    {
        return new AuthContext(
            accessKeyId: 'AKIATESTKEY00000000X',
            secret: 'secret',
            ownerId: 1,
            allowedBuckets: null,
            region: 'us-east-1',
            shortDate: '20261218',
            payloadHash: $payloadHash,
            isPresigned: false,
        );
    }
}
