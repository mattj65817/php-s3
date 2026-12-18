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

/**
 * One S3 CORSRule. Matching follows Amazon S3: origins compare
 * case-sensitively, methods exactly, request headers case-insensitively,
 * and a pattern may hold at most one `*`, which matches any run of
 * characters (including none).
 *
 * Part of php-s3 (https://github.com/Luckyyaduvanshiofficial/php-s3).
 */
final class CorsRule
{
    /** The only methods S3 accepts in AllowedMethod. */
    public const METHODS = ['GET', 'PUT', 'HEAD', 'POST', 'DELETE'];

    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     * @param list<string> $exposeHeaders
     */
    public function __construct(
        public readonly array $allowedOrigins,
        public readonly array $allowedMethods,
        public readonly array $allowedHeaders = [],
        public readonly array $exposeHeaders = [],
        public readonly ?int $maxAgeSeconds = null,
        public readonly ?string $id = null,
    ) {
    }

    public function matchesOrigin(string $origin): bool
    {
        foreach ($this->allowedOrigins as $pattern) {
            if (self::wildcardMatch($pattern, $origin)) {
                return true;
            }
        }

        return false;
    }

    public function matchesMethod(string $method): bool
    {
        return in_array($method, $this->allowedMethods, true);
    }

    /** Every requested header must match at least one AllowedHeader. */
    public function allowsHeaders(array $requestHeaders): bool
    {
        foreach ($requestHeaders as $header) {
            $allowed = false;
            foreach ($this->allowedHeaders as $pattern) {
                if (self::wildcardMatch(strtolower($pattern), strtolower($header))) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Access-Control-Allow-Origin value for a matched origin: S3 answers `*`
     * when only the bare `*` pattern admits the origin, and echoes the origin
     * when a specific (or partly wildcarded) pattern does.
     */
    public function allowOriginFor(string $origin): string
    {
        foreach ($this->allowedOrigins as $pattern) {
            if ($pattern !== '*' && self::wildcardMatch($pattern, $origin)) {
                return $origin;
            }
        }

        return in_array('*', $this->allowedOrigins, true) ? '*' : $origin;
    }

    /** A pattern with no `*` matches itself; one `*` matches any run of characters. */
    public static function wildcardMatch(string $pattern, string $value): bool
    {
        $star = strpos($pattern, '*');
        if ($star === false) {
            return $pattern === $value;
        }
        $prefix = substr($pattern, 0, $star);
        $suffix = substr($pattern, $star + 1);

        return strlen($value) >= strlen($prefix) + strlen($suffix)
            && str_starts_with($value, $prefix)
            && str_ends_with($value, $suffix);
    }

    /** @return array<string, mixed> storage form (see CorsConfiguration::toJson) */
    public function toArray(): array
    {
        return array_filter([
            'ID' => $this->id,
            'AllowedOrigins' => $this->allowedOrigins,
            'AllowedMethods' => $this->allowedMethods,
            'AllowedHeaders' => $this->allowedHeaders,
            'ExposeHeaders' => $this->exposeHeaders,
            'MaxAgeSeconds' => $this->maxAgeSeconds,
        ], static fn (mixed $v): bool => $v !== null && $v !== []);
    }
}
