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
use Sw5CommunitySecurity\Components\ApiGuard\ApiUserName;

final class ApiUserNameTest extends TestCase
{
    public function testNameFromHeader(): void
    {
        static::assertSame('demo', ApiUserName::fromHeader('Basic ' . base64_encode('demo:a:b')));
        static::assertSame('demo', ApiUserName::fromHeader('Digest username="demo", realm="r", nonce="n"'));
        static::assertNull(ApiUserName::fromHeader('Basic %%%'));
        static::assertNull(ApiUserName::fromHeader('Basic ' . base64_encode('demo')));
        static::assertNull(ApiUserName::fromHeader('Bearer abc'));
        static::assertNull(ApiUserName::fromHeader(''));
    }

    public function testComparison(): void
    {
        static::assertTrue(ApiUserName::mayMatchOther('dem_'));
        static::assertTrue(ApiUserName::mayMatchOther('d%'));
        static::assertFalse(ApiUserName::mayMatchOther('demo'));
        static::assertTrue(ApiUserName::isSame('api_User', 'api_user'));
        static::assertFalse(ApiUserName::isSame('dem_', 'demo'));
    }
}
