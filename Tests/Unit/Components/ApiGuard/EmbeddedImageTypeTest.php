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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\ApiGuard\EmbeddedImageType;

#[CoversClass(EmbeddedImageType::class)]
final class EmbeddedImageTypeTest extends TestCase
{
    #[DataProvider('sources')]
    public function testMediaType(string $source, bool $allowed): void
    {
        static::assertSame($allowed, EmbeddedImageType::isAllowed($source));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sources(): iterable
    {
        yield 'png' => ['data:image/png;base64,AAAA', true];
        yield 'jpeg' => ['data:image/jpeg;base64,AAAA', true];
        yield 'jpg' => ['data:image/jpg;base64,AAAA', true];
        yield 'svg' => ['data:image/svg+xml;charset=utf-8;base64,AAAA', true];
        yield 'upper case' => ['data:image/PNG;base64,AAAA', true];
        yield 'not base64' => ['data:image/gif,AAAA', true];
        yield 'web address' => ['https://www.example.com/image.png', true];
        yield 'other data' => ['data:application/pdf;base64,AAAA', true];
        yield 'unknown type' => ['data:image/other;base64,AAAA', false];
        yield 'type with slash' => ['data:image/png/x;base64,AAAA', false];
        yield 'no type' => ['data:image', false];
        yield 'other prefix' => ['data:x-image/png,data:image/png;base64,AAAA', false];
        yield 'other wrapper' => ['test:data:image/png;base64,AAAA', false];
    }
}
