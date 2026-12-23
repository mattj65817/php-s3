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

namespace PhpS3\S3;

use PhpS3\S3\Exception\S3Exception;

/**
 * The folders of a bucket whose objects anyone may download without a
 * signature. Grants GetObject and HeadObject only: never listing, never
 * writes, never another bucket.
 *
 * Every prefix is non-empty and ends with "/", so "public" cannot also
 * expose "public-drafts/" and no value can open a whole bucket. Matching is a
 * case-sensitive byte comparison against the decoded key; there are no
 * wildcards.
 *
 * Part of php-s3 (https://github.com/Luckyyaduvanshiofficial/php-s3).
 */
final class PublicPrefixes
{
    public const MAX_PREFIXES = 100;

    /** @param list<string> $prefixes validated, each ending with "/" */
    private function __construct(public readonly array $prefixes)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * One bucket-relative folder per line; blank lines are ignored and a
     * missing trailing slash is added.
     *
     * @throws \InvalidArgumentException with a message fit for the console
     */
    public static function fromText(string $text): self
    {
        $prefixes = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line, " \t");
            if ($line === '') {
                continue;
            }
            if (!mb_check_encoding($line, 'UTF-8')) {
                throw new \InvalidArgumentException('Public folders must be valid UTF-8.');
            }
            if (str_contains($line, '*')) {
                throw new \InvalidArgumentException("Public folder '{$line}': wildcards are not supported. Enter the folder itself, for example public/pictures/.");
            }
            $prefix = rtrim($line, '/') . '/';
            try {
                KeySanitizer::validate($prefix);
            } catch (S3Exception $e) {
                throw new \InvalidArgumentException("Public folder '{$line}': " . $e->awsMessage);
            }
            if (!in_array($prefix, $prefixes, true)) {
                $prefixes[] = $prefix;
            }
        }
        if (count($prefixes) > self::MAX_PREFIXES) {
            throw new \InvalidArgumentException('A bucket can have at most ' . self::MAX_PREFIXES . ' public folders.');
        }
        sort($prefixes, SORT_STRING);

        return new self($prefixes);
    }

    /** Stored form. Anything unreadable or malformed grants nothing. */
    public static function fromJson(?string $json): self
    {
        $decoded = $json === null ? null : json_decode($json, true);
        if (!is_array($decoded)) {
            return self::none();
        }

        return new self(array_values(array_filter(
            $decoded,
            static fn (mixed $p): bool => is_string($p) && $p !== '/' && str_ends_with($p, '/'),
        )));
    }

    /** Null when empty, so "no public folders" is a plain NULL column. */
    public function toJson(): ?string
    {
        return $this->prefixes === []
            ? null
            : json_encode($this->prefixes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function toText(): string
    {
        return implode("\n", $this->prefixes);
    }

    public function allows(string $key): bool
    {
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
