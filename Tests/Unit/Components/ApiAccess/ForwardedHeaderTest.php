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

namespace Sw5CommunitySecurity\Tests\Unit\Components\ApiAccess;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\ApiAccess\ForwardedHeader;

#[CoversClass(ForwardedHeader::class)]
final class ForwardedHeaderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function headerProvider(): iterable
    {
        yield 'empty' => ['', true];
        yield 'address' => ['for=192.0.2.1;proto=https', true];
        yield 'chain with quoted IPv6 address' => ['for="[2001:db8::1]:4711", for=192.0.2.1', true];
        yield 'escaped quote' => ['for="a\"b", for=192.0.2.1', true];
        yield 'quoted string that is not closed' => ['for=192.0.2.1, for="x', false];
        yield 'escaped closing quote' => ['for="x\\"', false];
        yield 'very long value' => ['for="' . str_repeat('x', 5000) . '"', false];
    }

    #[DataProvider('headerProvider')]
    public function testIsReadable(string $header, bool $expected): void
    {
        static::assertSame($expected, ForwardedHeader::isReadable($header));
    }
}
