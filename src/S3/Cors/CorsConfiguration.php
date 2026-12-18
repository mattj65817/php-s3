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

namespace PhpS3\S3\Cors;

use PhpS3\S3\Exception\S3Exception;
use PhpS3\S3\Xml\XmlParser;

/**
 * A bucket's CORS configuration: an ordered list of 1 to 100 rules with
 * the shape and limits of Amazon S3's CORSConfiguration. Built from a
 * PutBucketCors document (validated) or from storage (trusted JSON), and
 * evaluated in order: the first matching rule wins.
 *
 * Part of php-s3 (https://github.com/Luckyyaduvanshiofficial/php-s3).
 */
final class CorsConfiguration
{
    public const MAX_RULES = 100;
    public const MAX_BYTES = 65536;
    private const MAX_ID_LENGTH = 255;
    /** RFC 9110 token characters, the only ones a header name may use. */
    private const HEADER_NAME = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

    /** @param list<CorsRule> $rules */
    public function __construct(public readonly array $rules)
    {
    }

    /**
     * Parse and validate a PutBucketCors body. Structural problems are
     * MalformedXML; values S3 rejects by meaning (an unknown method, a second
     * wildcard) are InvalidRequest, as on S3.
     *
     * @throws S3Exception
     */
    public static function fromXml(string $xml): self
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw S3Exception::malformedXml('The CORS configuration must be 64 KB or smaller.');
        }

        $rawRules = XmlParser::corsConfiguration($xml);
        if ($rawRules === []) {
            throw S3Exception::malformedXml('The CORS configuration must contain at least one CORSRule.');
        }
        if (count($rawRules) > self::MAX_RULES) {
            throw S3Exception::malformedXml('The CORS configuration can contain at most ' . self::MAX_RULES . ' rules.');
        }

        $rules = [];
        foreach ($rawRules as $raw) {
            $rules[] = self::validatedRule($raw);
        }

        return new self($rules);
    }

    /** Stored form: a JSON list of rules keyed like the S3 API's JSON shape. */
    public function toJson(): string
    {
        return json_encode(
            array_map(static fn (CorsRule $r): array => $r->toArray(), $this->rules),
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /** Rebuild from toJson() output; null when the stored value is unusable. */
    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || $data === []) {
            return null;
        }

        $strings = static fn (mixed $v): array => is_array($v) ? array_values(array_map('strval', $v)) : [];
        $rules = [];
        foreach ($data as $r) {
            if (!is_array($r)) {
                return null;
            }
            $rules[] = new CorsRule(
                allowedOrigins: $strings($r['AllowedOrigins'] ?? null),
                allowedMethods: $strings($r['AllowedMethods'] ?? null),
                allowedHeaders: $strings($r['AllowedHeaders'] ?? null),
                exposeHeaders: $strings($r['ExposeHeaders'] ?? null),
                maxAgeSeconds: isset($r['MaxAgeSeconds']) ? (int) $r['MaxAgeSeconds'] : null,
                id: isset($r['ID']) ? (string) $r['ID'] : null,
            );
        }

        return new self($rules);
    }

    /**
     * Preflight: the first rule admitting the origin, the requested method
     * and every requested header.
     *
     * @param list<string> $requestHeaders
     */
    public function matchPreflight(string $origin, string $method, array $requestHeaders): ?CorsRule
    {
        foreach ($this->rules as $rule) {
            if ($rule->matchesOrigin($origin) && $rule->matchesMethod($method) && $rule->allowsHeaders($requestHeaders)) {
                return $rule;
            }
        }

        return null;
    }

    /** Actual request: the first rule admitting the origin and the method. */
    public function matchActual(string $origin, string $method): ?CorsRule
    {
        foreach ($this->rules as $rule) {
            if ($rule->matchesOrigin($origin) && $rule->matchesMethod($method)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * @param array{ID: ?string, AllowedOrigin: list<string>, AllowedMethod: list<string>, AllowedHeader: list<string>, ExposeHeader: list<string>, MaxAgeSeconds: ?string} $raw
     */
    private static function validatedRule(array $raw): CorsRule
    {
        if ($raw['AllowedOrigin'] === [] || $raw['AllowedMethod'] === []) {
            throw S3Exception::malformedXml('Each CORSRule must have at least one AllowedOrigin and one AllowedMethod.');
        }

        foreach ($raw['AllowedMethod'] as $method) {
            if (!in_array($method, CorsRule::METHODS, true)) {
                throw S3Exception::invalidRequest("Found unsupported HTTP method in CORS config. Unsupported method is {$method}");
            }
        }
        foreach ($raw['AllowedOrigin'] as $origin) {
            if ($origin === '' || preg_match('/[\x00-\x20\x7f]/', $origin)) {
                throw S3Exception::malformedXml('AllowedOrigin must be a non-empty origin without whitespace.');
            }
            if (substr_count($origin, '*') > 1) {
                throw S3Exception::invalidRequest("AllowedOrigin \"{$origin}\" can not have more than one wildcard.");
            }
        }
        foreach ($raw['AllowedHeader'] as $header) {
            if (!preg_match(self::HEADER_NAME, $header)) {
                throw S3Exception::invalidRequest("AllowedHeader \"{$header}\" is not a valid header name.");
            }
            if (substr_count($header, '*') > 1) {
                throw S3Exception::invalidRequest("AllowedHeader \"{$header}\" can not have more than one wildcard.");
            }
        }
        foreach ($raw['ExposeHeader'] as $header) {
            if (!preg_match(self::HEADER_NAME, $header)) {
                throw S3Exception::invalidRequest("ExposeHeader \"{$header}\" is not a valid header name.");
            }
        }

        $maxAge = null;
        if ($raw['MaxAgeSeconds'] !== null) {
            if (!preg_match('/^\d{1,9}$/', $raw['MaxAgeSeconds'])) {
                throw S3Exception::malformedXml('MaxAgeSeconds must be a non-negative integer.');
            }
            $maxAge = (int) $raw['MaxAgeSeconds'];
        }

        $id = $raw['ID'] === '' ? null : $raw['ID'];
        if ($id !== null && strlen($id) > self::MAX_ID_LENGTH) {
            throw S3Exception::invalidRequest('The ID of a CORSRule can be at most ' . self::MAX_ID_LENGTH . ' characters.');
        }

        return new CorsRule(
            allowedOrigins: $raw['AllowedOrigin'],
            allowedMethods: array_values(array_unique($raw['AllowedMethod'])),
            allowedHeaders: $raw['AllowedHeader'],
            exposeHeaders: $raw['ExposeHeader'],
            maxAgeSeconds: $maxAge,
            id: $id,
        );
    }
}
