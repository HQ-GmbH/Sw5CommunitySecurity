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

namespace Sw5CommunitySecurity\Tests\Unit\Components\ApiGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\ApiGuard\DownloadFileNames;
use Sw5CommunitySecurity\Components\UploadGuard\UploadInspector;

final class DownloadFileNamesTest extends TestCase
{
    public function testBlockedNamesAreFoundInNestedData(): void
    {
        foreach ([
            ['esd' => ['file' => 'https://example.com/a.php']],
            ['mainDetail' => ['esd' => ['file' => 'https://example.com/a.phar.zip']]],
            [['variants' => [['number' => 'x'], ['esd' => ['file' => 'https://example.com/.htaccess']]]]],
            ['esd' => ['file' => ['x']]],
        ] as $data) {
            static::assertTrue(DownloadFileNames::containsBlocked($data, new UploadInspector()));
        }
    }

    public function testOtherDataIsAccepted(): void
    {
        foreach ([
            [],
            ['esd' => null],
            ['esd' => ['file' => null, 'serials' => [['serialnumber' => 'a.php']]]],
            ['mainDetail' => ['esd' => ['file' => 'https://example.com/manual.pdf?version=2']]],
            ['file' => 'a.php'],
        ] as $data) {
            static::assertFalse(DownloadFileNames::containsBlocked($data, new UploadInspector()));
        }
    }
}
