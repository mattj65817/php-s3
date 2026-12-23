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

use PhpS3\S3\PublicPrefixes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicPrefixesTest extends TestCase
{
    public function testTextIsNormalized(): void
    {
        $p = PublicPrefixes::fromText("  public/pictures \r\n\r\nassets/\npublic/pictures/\n");

        self::assertSame(['assets/', 'public/pictures/'], $p->prefixes);
        self::assertSame("assets/\npublic/pictures/", $p->toText());
        self::assertSame($p->prefixes, PublicPrefixes::fromJson($p->toJson())->prefixes);
    }

    public function testOnlyKeysInsideTheFolderMatch(): void
    {
        $p = PublicPrefixes::fromText('public/pictures');

        self::assertTrue($p->allows('public/pictures/a.jpg'));
        self::assertTrue($p->allows('public/pictures/2026/b.jpg'));
        foreach (['public/pictures', 'public/pictures-private/a.jpg', 'public/a.jpg', 'Public/pictures/a.jpg', 'x/public/pictures/a.jpg', ''] as $key) {
            self::assertFalse($p->allows($key), $key);
        }
    }

    public function testNoFoldersIsStoredAsNullAndAllowsNothing(): void
    {
        $p = PublicPrefixes::fromText(" \n\n");

        self::assertNull($p->toJson());
        self::assertFalse($p->allows('a'));
    }

    #[DataProvider('rejected')]
    public function testRejectsPrefixesThatAreTooBroadOrInvalid(string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PublicPrefixes::fromText($text);
    }

    public static function rejected(): iterable
    {
        yield 'whole bucket' => ['/'];
        yield 'leading slash' => ['/public/'];
        yield 'wildcard' => ['public/*'];
        yield 'bare wildcard' => ['*'];
        yield 'control character' => ["pub\x01lic"];
        yield 'invalid UTF-8' => ["pub\xFFlic"];
        yield 'too long' => [str_repeat('a', 1024)];
        yield 'too many' => [implode("\n", range(1, 101))];
    }

    #[DataProvider('malformed')]
    public function testMalformedStoredValuesGrantNothing(?string $json): void
    {
        self::assertSame([], PublicPrefixes::fromJson($json)->prefixes);
    }

    public static function malformed(): iterable
    {
        yield [null];
        yield [''];
        yield ['{'];
        yield ['"public/"'];
        yield ['["", "/", "public", 5, null, ["a/"]]'];
    }
}
