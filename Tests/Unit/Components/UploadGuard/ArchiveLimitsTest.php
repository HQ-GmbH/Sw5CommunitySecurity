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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\UploadGuard\ArchiveLimits;
use ZipArchive;

final class ArchiveLimitsTest extends TestCase
{
    #[RequiresPhpExtension('zip')]
    public function testNumberOfFilesAndSize(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sw5cs');
        $zip = new ZipArchive();
        static::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('emotion.json', '{}');
        $zip->addFromString('images/a.txt', str_repeat('a', 1000));
        $zip->close();

        try {
            static::assertFalse(ArchiveLimits::isExceeded($path));
            static::assertFalse(ArchiveLimits::isExceeded($path, 2, 1002));
            static::assertTrue(ArchiveLimits::isExceeded($path, 1));
            static::assertTrue(ArchiveLimits::isExceeded($path, 2, 1001));
        } finally {
            unlink($path);
        }
    }

    public function testOtherFilesAreLeftToShopware(): void
    {
        static::assertFalse(ArchiveLimits::isExceeded(__FILE__, 0, 0));
        static::assertFalse(ArchiveLimits::isExceeded(__FILE__ . '.missing', 0, 0));
    }
}
