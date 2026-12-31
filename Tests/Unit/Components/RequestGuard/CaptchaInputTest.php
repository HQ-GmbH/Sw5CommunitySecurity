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
use Sw5CommunitySecurity\Components\RequestGuard\CaptchaInput;

#[CoversClass(CaptchaInput::class)]
final class CaptchaInputTest extends TestCase
{
    /**
     * @param mixed $startValue
     * @param mixed $input
     */
    #[DataProvider('inputs')]
    public function testInput($startValue, $input, bool $incomplete): void
    {
        static::assertSame($incomplete, CaptchaInput::isIncomplete($startValue, $input));
    }

    /**
     * @return iterable<string, array{mixed, mixed, bool}>
     */
    public static function inputs(): iterable
    {
        yield 'no captcha' => [null, null, false];
        yield 'other method' => [null, 'a', false];
        yield 'complete' => ['start', 'ab12c', false];
        yield 'with spaces' => ['start', ' ab 12c ', false];
        yield 'missing' => ['start', null, true];
        yield 'empty' => ['start', '', true];
        yield 'short' => ['start', 'a', true];
        yield 'long' => ['start', 'ab12cd', true];
        yield 'list' => ['start', ['ab12c'], true];
    }
}
