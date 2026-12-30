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

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\RequestGuard\CheckoutReturnValues;

/**
 * Only harmless markers are used; nothing here is a working attack.
 */
final class CheckoutReturnValuesTest extends TestCase
{
    public function testIdentifiersAreKept(): void
    {
        $input = [
            'token' => 'EC-5AB12345CD678901E',
            'payerId' => 'QYR5Z8XDVJNXQ',
            'basketId' => hash('sha256', 'marker'),
            'sComment' => 'Bitte "klingeln"',
        ];

        static::assertSame([$input, []], CheckoutReturnValues::clean($input, 'query'));
        static::assertSame([['basketId' => 'abc', 'token' => ''], []], CheckoutReturnValues::clean(['basketId' => 'abc', 'token' => ''], 'query'));
        static::assertSame([['token' => 12], []], CheckoutReturnValues::clean(['token' => 12], 'query'));
        static::assertSame([[], []], CheckoutReturnValues::clean([], 'query'));
    }

    public function testOtherValuesAreCleared(): void
    {
        $input = ['token' => 'a"b', 'payerId' => ['a'], 'basketId' => "abc\n", 'sComment' => 'a"b'];

        [$cleaned, $removed] = CheckoutReturnValues::clean($input, 'post');

        static::assertSame(['token' => null, 'payerId' => null, 'basketId' => null, 'sComment' => 'a"b'], $cleaned);
        static::assertSame([
            'post.token' => [CheckoutReturnValues::RULE],
            'post.payerId' => [CheckoutReturnValues::RULE],
            'post.basketId' => [CheckoutReturnValues::RULE],
        ], $removed);
    }
}
