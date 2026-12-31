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

namespace Sw5CommunitySecurity\Tests\Unit\Components\RequestGuard;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\RequestGuard\FilterLibrary;

#[CoversClass(FilterLibrary::class)]
final class FilterLibraryTest extends TestCase
{
    #[DataProvider('versions')]
    public function testOutdated(?string $installed, bool $outdated): void
    {
        static::assertSame($outdated, FilterLibrary::isOutdated($installed));
    }

    /**
     * @return iterable<array{string|null, bool}>
     */
    public static function versions(): iterable
    {
        yield [null, false];
        yield ['4.1.41.0', true];
        yield ['4.1.53.0', false];
        yield ['4.2.6.0', false];
        yield ['dev-master', false];
    }

    /**
     * Included unchanged; version and checksums as documented.
     */
    public function testIncludedFiles(): void
    {
        $directory = __DIR__ . '/../../../../Lib/anti-xss/';
        $origin = (string) file_get_contents($directory . 'ORIGIN.md');

        static::assertStringContainsString('- Version: ' . FilterLibrary::VERSION . ' ', $origin);
        foreach (['AntiXSS.php', 'data/entities_fallback.php'] as $file) {
            static::assertStringContainsString((string) hash_file('sha256', $directory . $file), $origin);
        }
    }
}
