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

namespace PhpS3\S3\Handlers;

use PhpS3\Auth\AuthContext;
use PhpS3\Http\Request;
use PhpS3\Http\Response;
use PhpS3\Meta\BucketRepository;
use PhpS3\S3\BucketNameValidator;
use PhpS3\S3\Cors\CorsConfiguration;
use PhpS3\S3\Cors\CorsRule;
use PhpS3\S3\Exception\S3Exception;
use PhpS3\S3\S3Operation;
use PhpS3\S3\Xml\Xml;
use PhpS3\S3\Xml\XmlParser;

/**
 * Bucket CORS, as Amazon S3 implements it:
 *  - GetBucketCors, PutBucketCors, DeleteBucketCors (SigV4, bucket owner only)
 *  - unauthenticated OPTIONS preflight against a bucket or object path
 *  - Access-Control-* headers on actual responses whose Origin and method
 *    match a rule, error responses included
 *
 * CORS covers the S3 API only; /_admin never reaches this class.
 *
 * Part of php-s3 (https://github.com/Luckyyaduvanshiofficial/php-s3).
 */
final class CorsHandler
{
    private const PREFLIGHT_VARY = 'Origin, Access-Control-Request-Headers, Access-Control-Request-Method';

    public function __construct(private readonly BucketRepository $buckets)
    {
    }

    public function handle(Request $request, AuthContext $auth, string $bucket, S3Operation $op): Response
    {
        BucketNameValidator::validate($bucket);

        $row = $this->buckets->findByName($bucket);
        if ($row === null) {
            throw S3Exception::noSuchBucket($bucket);
        }
        if ((int) $row['owner_id'] !== $auth->ownerId) {
            throw S3Exception::accessDenied('/' . $bucket);
        }

        return match ($op) {
            S3Operation::BucketCorsGet => $this->get($bucket),
            S3Operation::BucketCorsPut => $this->put($request, $auth, (int) $row['id']),
            S3Operation::BucketCorsDelete => $this->delete((int) $row['id']),
            default => throw S3Exception::methodNotAllowed(),
        };
    }

    private function get(string $bucket): Response
    {
        $config = $this->buckets->findCors($bucket);
        if ($config === null) {
            throw S3Exception::noSuchCorsConfiguration($bucket);
        }

        return Response::make(200, Xml::corsConfiguration($config), ['Content-Type' => 'application/xml']);
    }

    private function put(Request $request, AuthContext $auth, int $bucketId): Response
    {
        if (str_starts_with($auth->payloadHash, 'STREAMING-')) {
            throw S3Exception::invalidRequest('PutBucketCors does not accept an aws-chunked body.');
        }

        $body = XmlParser::readBody($request->bodyStream());

        if (preg_match('/^[a-f0-9]{64}$/', $auth->payloadHash) && !hash_equals($auth->payloadHash, hash('sha256', $body))) {
            throw S3Exception::xAmzContentSha256Mismatch();
        }
        // Content-MD5 is optional here, as on S3; when sent it must match.
        $contentMd5 = $request->contentMd5();
        if ($contentMd5 !== null && trim($contentMd5) !== '') {
            $expected = base64_decode(trim($contentMd5), true);
            if ($expected === false || !hash_equals($expected, md5($body, true))) {
                throw S3Exception::badDigest();
            }
        }

        $this->buckets->putCors($bucketId, CorsConfiguration::fromXml($body));

        return Response::make(200);
    }

    private function delete(int $bucketId): Response
    {
        $this->buckets->deleteCors($bucketId);

        return Response::make(204);
    }

    /**
     * OPTIONS preflight. Unauthenticated, like S3: the answer depends only on
     * the bucket's rules, never on who asks.
     *
     * @throws S3Exception BadRequest without Origin/Access-Control-Request-Method,
     *                     AccessForbidden (403) when no rule matches
     */
    public function preflight(Request $request, string $bucket, ?string $key): Response
    {
        $origin = $request->header('origin');
        if ($origin === null) {
            throw S3Exception::badRequest('Insufficient information. Origin request header needed.');
        }
        $method = $request->header('access-control-request-method');
        if ($method === null) {
            throw S3Exception::badRequest('Insufficient information. Access-Control-Request-Method request header needed.');
        }
        $method = trim($method);
        $resourceType = $key === null ? 'BUCKET' : 'OBJECT';

        $config = $this->configFor($bucket);
        if ($config === null) {
            throw S3Exception::corsNotEnabled($method, $resourceType);
        }

        $requestHeaders = self::requestHeaders($request->header('access-control-request-headers'));
        foreach ($requestHeaders as $name) {
            // A `*` rule would admit anything; only header names are echoed back.
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/', $name)) {
                throw S3Exception::corsNotAllowed($method, $resourceType);
            }
        }
        $rule = $config->matchPreflight($origin, $method, $requestHeaders);
        if ($rule === null) {
            throw S3Exception::corsNotAllowed($method, $resourceType);
        }

        $headers = $this->allowOriginHeaders($rule, $origin);
        $headers['Access-Control-Allow-Methods'] = implode(', ', $rule->allowedMethods);
        if ($requestHeaders !== []) {
            $headers['Access-Control-Allow-Headers'] = implode(', ', $requestHeaders);
        }
        if ($rule->exposeHeaders !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $rule->exposeHeaders);
        }
        if ($rule->maxAgeSeconds !== null) {
            $headers['Access-Control-Max-Age'] = (string) $rule->maxAgeSeconds;
        }
        $headers['Vary'] = self::PREFLIGHT_VARY;
        $headers['Content-Length'] = '0';

        return Response::make(200, '', $headers);
    }

    /**
     * Add CORS headers to an actual (non-preflight) response when the
     * request's Origin and method match a rule. Never fails the request: no
     * Origin, no configuration, no match or a metadata error all return the
     * response unchanged.
     */
    public function decorate(Request $request, Response $response, string $bucket): Response
    {
        $origin = $request->header('origin');
        if ($origin === null || !in_array($request->method, CorsRule::METHODS, true)) {
            return $response;
        }

        try {
            $config = $this->configFor($bucket);
        } catch (\Throwable) {
            return $response;
        }
        $rule = $config?->matchActual($origin, $request->method);
        if ($rule === null) {
            return $response;
        }

        $headers = $this->allowOriginHeaders($rule, $origin);
        if ($rule->exposeHeaders !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $rule->exposeHeaders);
        }
        $headers['Vary'] = self::mergeVary($response->headers, 'Origin');

        return $response->withHeaders($headers);
    }

    private function configFor(string $bucket): ?CorsConfiguration
    {
        try {
            BucketNameValidator::validate($bucket);
        } catch (S3Exception) {
            return null;
        }

        return $this->buckets->findCors($bucket);
    }

    /** @return array<string, string> */
    private function allowOriginHeaders(CorsRule $rule, string $origin): array
    {
        $allow = $rule->allowOriginFor($origin);
        $headers = ['Access-Control-Allow-Origin' => $allow];
        if ($allow !== '*') {
            // S3 sends this whenever it echoes a specific origin.
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        return $headers;
    }

    /** @return list<string> lowercased, de-duplicated Access-Control-Request-Headers entries */
    public static function requestHeaders(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        $out = [];
        foreach (explode(',', $value) as $part) {
            $name = strtolower(trim($part));
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** @param array<string, string> $headers */
    private static function mergeVary(array $headers, string $add): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Vary') === 0 && trim($value) !== '') {
                $parts = array_map('trim', explode(',', $value));
                foreach ($parts as $p) {
                    if (strcasecmp($p, $add) === 0) {
                        return $value;
                    }
                }

                return $value . ', ' . $add;
            }
        }

        return $add;
    }
}
