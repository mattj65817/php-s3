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

use PhpS3\S3\Cors\CorsConfiguration;
use PhpS3\S3\Cors\CorsRule;
use PhpS3\S3\Exception\S3Exception;
use PhpS3\S3\Xml\Xml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PutBucketCors parsing and validation, and S3's rule-matching semantics. */
final class CorsConfigurationTest extends TestCase
{
    private const NS = 'xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

    private static function doc(string $rules): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><CORSConfiguration ' . self::NS . '>' . $rules . '</CORSConfiguration>';
    }

    /* ---------------------------------------------------------- parsing */

    public function testParsesEveryFieldInOrder(): void
    {
        $config = CorsConfiguration::fromXml(self::doc(
            '<CORSRule><ID>upload</ID><AllowedHeader>*</AllowedHeader>'
            . '<AllowedMethod>PUT</AllowedMethod><AllowedMethod>GET</AllowedMethod>'
            . '<AllowedOrigin>https://app.example.com</AllowedOrigin>'
            . '<ExposeHeader>ETag</ExposeHeader><ExposeHeader>x-amz-request-id</ExposeHeader>'
            . '<MaxAgeSeconds>3000</MaxAgeSeconds></CORSRule>'
            . '<CORSRule><AllowedMethod>HEAD</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule>',
        ));

        self::assertCount(2, $config->rules);
        $first = $config->rules[0];
        self::assertSame('upload', $first->id);
        self::assertSame(['https://app.example.com'], $first->allowedOrigins);
        self::assertSame(['PUT', 'GET'], $first->allowedMethods);
        self::assertSame(['*'], $first->allowedHeaders);
        self::assertSame(['ETag', 'x-amz-request-id'], $first->exposeHeaders);
        self::assertSame(3000, $first->maxAgeSeconds);

        $second = $config->rules[1];
        self::assertNull($second->id);
        self::assertSame([], $second->allowedHeaders);
        self::assertSame([], $second->exposeHeaders);
        self::assertNull($second->maxAgeSeconds);
    }

    public function testAcceptsDocumentWithoutNamespace(): void
    {
        $config = CorsConfiguration::fromXml(
            '<CORSConfiguration><CORSRule><AllowedMethod>GET</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule></CORSConfiguration>',
        );
        self::assertCount(1, $config->rules);
    }

    public function testGetBucketCorsDocumentRoundTrips(): void
    {
        $original = CorsConfiguration::fromXml(self::doc(
            '<CORSRule><ID>a&amp;b</ID><AllowedHeader>Content-Type</AllowedHeader><AllowedMethod>PUT</AllowedMethod>'
            . '<AllowedOrigin>https://*.example.com</AllowedOrigin><ExposeHeader>ETag</ExposeHeader>'
            . '<MaxAgeSeconds>0</MaxAgeSeconds></CORSRule>',
        ));

        $xml = Xml::corsConfiguration($original);
        self::assertStringContainsString('<CORSConfiguration ' . self::NS . '>', $xml);
        self::assertStringContainsString('<ID>a&amp;b</ID>', $xml);
        self::assertStringContainsString('<MaxAgeSeconds>0</MaxAgeSeconds>', $xml);
        self::assertEquals($original, CorsConfiguration::fromXml($xml));
    }

    public function testStoredJsonRoundTrips(): void
    {
        $original = CorsConfiguration::fromXml(self::doc(
            '<CORSRule><ID>r1</ID><AllowedHeader>*</AllowedHeader><AllowedMethod>GET</AllowedMethod>'
            . '<AllowedOrigin>https://a.example</AllowedOrigin><ExposeHeader>ETag</ExposeHeader><MaxAgeSeconds>60</MaxAgeSeconds></CORSRule>'
            . '<CORSRule><AllowedMethod>PUT</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule>',
        ));

        $json = $original->toJson();
        self::assertStringContainsString('"AllowedOrigins":["https://a.example"]', $json);
        self::assertEquals($original, CorsConfiguration::fromJson($json));
    }

    public function testCorruptStoredJsonIsTreatedAsNoConfiguration(): void
    {
        self::assertNull(CorsConfiguration::fromJson('not json'));
        self::assertNull(CorsConfiguration::fromJson('[]'));
        self::assertNull(CorsConfiguration::fromJson('["x"]'));
    }

    public function testOneHundredRulesAreAccepted(): void
    {
        $rule = '<CORSRule><AllowedMethod>GET</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule>';
        self::assertCount(100, CorsConfiguration::fromXml(self::doc(str_repeat($rule, 100)))->rules);
    }

    /* ------------------------------------------------------- validation */

    #[DataProvider('rejectedDocuments')]
    public function testRejectsInvalidDocuments(string $xml, string $code, string $messageFragment): void
    {
        try {
            CorsConfiguration::fromXml($xml);
            self::fail('Expected ' . $code);
        } catch (S3Exception $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame(400, $e->status);
            self::assertStringContainsString($messageFragment, $e->awsMessage);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function rejectedDocuments(): iterable
    {
        $get = '<AllowedMethod>GET</AllowedMethod>';
        $any = '<AllowedOrigin>*</AllowedOrigin>';

        yield 'empty body' => ['', 'MalformedXML', 'empty'];
        yield 'not XML' => ['<CORSConfiguration>', 'MalformedXML', 'not well-formed'];
        yield 'wrong root' => ['<LifecycleConfiguration/>', 'MalformedXML', 'CORSConfiguration'];
        yield 'no rules' => [self::doc(''), 'MalformedXML', 'at least one CORSRule'];
        yield 'too many rules' => [self::doc(str_repeat("<CORSRule>{$get}{$any}</CORSRule>", 101)), 'MalformedXML', 'at most 100'];
        yield 'unknown root child' => [self::doc("<CORSRule>{$get}{$any}</CORSRule><Extra/>"), 'MalformedXML', '<Extra>'];
        yield 'unknown rule child' => [self::doc("<CORSRule>{$get}{$any}<AllowedMethods>GET</AllowedMethods></CORSRule>"), 'MalformedXML', '<AllowedMethods>'];
        yield 'missing origin' => [self::doc("<CORSRule>{$get}</CORSRule>"), 'MalformedXML', 'AllowedOrigin'];
        yield 'missing method' => [self::doc("<CORSRule>{$any}</CORSRule>"), 'MalformedXML', 'AllowedMethod'];
        yield 'empty origin' => [self::doc("<CORSRule>{$get}<AllowedOrigin></AllowedOrigin></CORSRule>"), 'MalformedXML', 'must not be empty'];
        yield 'two MaxAgeSeconds' => [self::doc("<CORSRule>{$get}{$any}<MaxAgeSeconds>1</MaxAgeSeconds><MaxAgeSeconds>2</MaxAgeSeconds></CORSRule>"), 'MalformedXML', 'only once'];
        yield 'negative MaxAgeSeconds' => [self::doc("<CORSRule>{$get}{$any}<MaxAgeSeconds>-1</MaxAgeSeconds></CORSRule>"), 'MalformedXML', 'MaxAgeSeconds'];
        yield 'DOCTYPE' => ['<!DOCTYPE CORSConfiguration [<!ENTITY e "*">]><CORSConfiguration><CORSRule>' . $get . '<AllowedOrigin>&e;</AllowedOrigin></CORSRule></CORSConfiguration>', 'MalformedXML', 'DOCTYPE'];
        yield 'unsupported method' => [self::doc("<CORSRule><AllowedMethod>PATCH</AllowedMethod>{$any}</CORSRule>"), 'InvalidRequest', 'Unsupported method is PATCH'];
        yield 'lowercase method' => [self::doc("<CORSRule><AllowedMethod>get</AllowedMethod>{$any}</CORSRule>"), 'InvalidRequest', 'Unsupported method is get'];
        yield 'two wildcards in origin' => [self::doc("<CORSRule>{$get}<AllowedOrigin>https://*.*.example</AllowedOrigin></CORSRule>"), 'InvalidRequest', 'more than one wildcard'];
        yield 'two wildcards in header' => [self::doc("<CORSRule>{$get}{$any}<AllowedHeader>x-*-*</AllowedHeader></CORSRule>"), 'InvalidRequest', 'more than one wildcard'];
        yield 'header with space' => [self::doc("<CORSRule>{$get}{$any}<AllowedHeader>bad header</AllowedHeader></CORSRule>"), 'InvalidRequest', 'not a valid header name'];
        yield 'expose header injection' => [self::doc("<CORSRule>{$get}{$any}<ExposeHeader>ETag&#13;&#10;X-Evil: 1</ExposeHeader></CORSRule>"), 'InvalidRequest', 'not a valid header name'];
        yield 'origin with whitespace' => [self::doc("<CORSRule>{$get}<AllowedOrigin>https://a b</AllowedOrigin></CORSRule>"), 'MalformedXML', 'AllowedOrigin'];
        yield 'ID too long' => [self::doc('<CORSRule><ID>' . str_repeat('x', 256) . "</ID>{$get}{$any}</CORSRule>"), 'InvalidRequest', 'ID'];
        yield 'over 64 KB' => [self::doc(str_repeat(' ', 65536)), 'MalformedXML', '64 KB'];
    }

    /* --------------------------------------------------------- matching */

    #[DataProvider('wildcardCases')]
    public function testWildcardMatch(string $pattern, string $value, bool $expected): void
    {
        self::assertSame($expected, CorsRule::wildcardMatch($pattern, $value));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function wildcardCases(): iterable
    {
        yield 'bare star matches anything' => ['*', 'https://x.example', true];
        yield 'bare star matches empty' => ['*', '', true];
        yield 'exact' => ['https://a.example', 'https://a.example', true];
        yield 'exact is case-sensitive' => ['https://a.example', 'https://A.example', false];
        yield 'exact does not prefix-match' => ['https://a.example', 'https://a.example.evil', false];
        yield 'subdomain wildcard' => ['https://*.example.com', 'https://app.example.com', true];
        yield 'subdomain wildcard deep' => ['https://*.example.com', 'https://a.b.example.com', true];
        yield 'subdomain wildcard wrong suffix' => ['https://*.example.com', 'https://example.com.evil', false];
        yield 'subdomain wildcard needs the dot' => ['https://*.example.com', 'https://example.com', false];
        yield 'scheme wildcard' => ['*://a.example', 'http://a.example', true];
        yield 'port wildcard' => ['http://localhost:*', 'http://localhost:5173', true];
        yield 'prefix and suffix may not overlap' => ['ab*ba', 'aba', false];
        yield 'star may match nothing' => ['ab*ba', 'abba', true];
        yield 'header prefix wildcard' => ['x-amz-*', 'x-amz-meta-a', true];
    }

    private static function rules(): CorsConfiguration
    {
        return CorsConfiguration::fromXml(self::doc(
            '<CORSRule><ID>uploads</ID><AllowedHeader>Content-Type</AllowedHeader><AllowedHeader>x-amz-*</AllowedHeader>'
            . '<AllowedMethod>PUT</AllowedMethod><AllowedOrigin>https://app.example.com</AllowedOrigin><ExposeHeader>ETag</ExposeHeader></CORSRule>'
            . '<CORSRule><ID>reads</ID><AllowedMethod>GET</AllowedMethod><AllowedMethod>HEAD</AllowedMethod>'
            . '<AllowedOrigin>https://*.example.com</AllowedOrigin></CORSRule>'
            . '<CORSRule><ID>anyone-get</ID><AllowedHeader>*</AllowedHeader><AllowedMethod>GET</AllowedMethod><AllowedOrigin>*</AllowedOrigin></CORSRule>',
        ));
    }

    public function testPreflightMatchesFirstRuleAdmittingOriginMethodAndHeaders(): void
    {
        $c = self::rules();

        self::assertSame('uploads', $c->matchPreflight('https://app.example.com', 'PUT', ['content-type'])?->id);
        self::assertSame('uploads', $c->matchPreflight('https://app.example.com', 'PUT', ['content-type', 'x-amz-meta-owner'])?->id);
        self::assertSame('uploads', $c->matchPreflight('https://app.example.com', 'PUT', [])?->id);
        // origin matches rule 1 but method does not; rule 2 takes GET
        self::assertSame('reads', $c->matchPreflight('https://app.example.com', 'GET', [])?->id);
        // rule 2 allows no headers, so a GET with a header falls through to rule 3
        self::assertSame('anyone-get', $c->matchPreflight('https://app.example.com', 'GET', ['range'])?->id);
        self::assertSame('anyone-get', $c->matchPreflight('https://other.test', 'GET', ['range'])?->id);
    }

    public function testPreflightRejections(): void
    {
        $c = self::rules();

        self::assertNull($c->matchPreflight('https://evil.test', 'PUT', []), 'origin');
        self::assertNull($c->matchPreflight('https://app.example.com', 'DELETE', []), 'method');
        self::assertNull($c->matchPreflight('https://app.example.com', 'PUT', ['authorization']), 'header');
        self::assertNull($c->matchPreflight('https://app.example.com', 'put', []), 'methods are case-sensitive');
        self::assertNull($c->matchPreflight('https://other.test', 'HEAD', []), 'wildcard rule allows only GET');
    }

    public function testRequestHeadersCompareCaseInsensitively(): void
    {
        self::assertSame('uploads', self::rules()->matchPreflight('https://app.example.com', 'PUT', ['Content-Type', 'X-Amz-Date'])?->id);
    }

    public function testActualRequestIgnoresHeaders(): void
    {
        $c = self::rules();

        self::assertSame('uploads', $c->matchActual('https://app.example.com', 'PUT')?->id);
        self::assertSame('reads', $c->matchActual('https://cdn.example.com', 'HEAD')?->id);
        self::assertSame('anyone-get', $c->matchActual('https://other.test', 'GET')?->id);
        self::assertNull($c->matchActual('https://other.test', 'PUT'));
    }

    public function testAllowOriginEchoesSpecificMatchesAndStarsTheBareWildcard(): void
    {
        $c = self::rules();

        self::assertSame('https://app.example.com', $c->rules[0]->allowOriginFor('https://app.example.com'));
        self::assertSame('https://cdn.example.com', $c->rules[1]->allowOriginFor('https://cdn.example.com'));
        self::assertSame('*', $c->rules[2]->allowOriginFor('https://other.test'));
    }
}
