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

namespace Sw5CommunitySecurity\Tests\Unit\Components\NumberRange;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\NumberRange\NumberChange;

final class NumberChangeTest extends TestCase
{
    /**
     * @dataProvider provideChanges
     */
    public function testResolve(?int $expected, int $current, ?string $submitted, ?string $loaded): void
    {
        static::assertSame($expected, NumberChange::resolve($current, $submitted, $loaded));
    }

    /**
     * @return iterable<string, array{int|null, int, string|null, string|null}>
     */
    public static function provideChanges(): iterable
    {
        yield 'only the description was changed, no order in between' => [20005, 20005, '20005', '20005'];
        yield 'only the description was changed, orders in between' => [20009, 20009, '20005', '20005'];
        yield 'higher number' => [30000, 20005, '30000', '20005'];
        yield 'higher number, orders in between' => [30000, 20009, '30000', '20005'];
        yield 'lower number on purpose' => [100, 20005, '100', '20005'];
        yield 'lower number, orders in between' => [null, 20009, '100', '20005'];
        yield 'number between the opened and the current one' => [null, 20009, '20007', '20005'];
        yield 'client without the opened number, lower' => [null, 20009, '20005', null];
        yield 'client without the opened number, same' => [20009, 20009, '20009', null];
        yield 'client without the opened number, higher' => [20010, 20009, '20010', null];
        yield 'client that sends no number' => [20009, 20009, null, null];
        yield 'zero is a number' => [0, 0, '0', '0'];
        yield 'no number' => [null, 20005, 'abc', '20005'];
        yield 'empty' => [null, 20005, '', '20005'];
        yield 'negative' => [null, 20005, '-1', '20005'];
    }
}
