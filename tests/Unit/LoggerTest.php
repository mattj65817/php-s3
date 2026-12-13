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

use PhpS3\Support\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    public function testWritesUtcTimeAndUppercaseLevelsToJsonLines(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'php_s3_log_');
        self::assertIsString($file);

        try {
            Logger::error('error message', file: $file);
            Logger::warn('warning message', file: $file);
            Logger::info('info message', file: $file);
            Logger::log('iNfO', 'mixed-case level', file: $file);

            $lines = file($file, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($lines);
            self::assertCount(4, $lines);

            foreach (['ERROR', 'WARN', 'INFO', 'INFO'] as $index => $level) {
                $entry = json_decode($lines[$index], true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($level, $entry['level']);
                self::assertArrayNotHasKey('ts', $entry);
                self::assertArrayHasKey('time', $entry);
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $entry['time']);
            }
        } finally {
            unlink($file);
        }
    }
}
