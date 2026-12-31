<?php

declare(strict_types=1);

/*
 * This file is part of Sw5CommunitySecurity.
 *
 * (c) HQ GmbH <https://www.hqgmbh.de>
 *
 * Licensed under the GNU General Public License v3.0.
 * See the LICENSE file distributed with this source code.
 */

namespace Sw5CommunitySecurity\Tests\Unit\Components\UploadGuard;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\UploadGuard\UploadEntry;

#[CoversClass(UploadEntry::class)]
final class UploadEntryTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function entryProvider(): iterable
    {
        $file = ['name' => 'a.pdf', 'type' => 'application/pdf', 'tmp_name' => '/tmp/phpX', 'error' => 0, 'size' => 1];
        yield 'single file' => [$file, true];
        yield 'single file, PHP 8.1' => [$file + ['full_path' => 'a.pdf'], true];
        yield 'no file selected' => [['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0], true];
        yield 'several files' => [array_map(static fn ($value): array => [$value, $value], $file), true];
        yield 'missing keys' => [['name' => ['x' => 'a'], 'type' => ['x' => 'b']], false];
        yield 'single value and list mixed' => [['type' => ['x']] + $file, false];
        yield 'no list' => ['a.pdf', false];
    }

    /**
     * @param mixed $entry
     */
    #[DataProvider('entryProvider')]
    public function testIsComplete($entry, bool $expected): void
    {
        static::assertSame($expected, UploadEntry::isComplete($entry));
    }
}
