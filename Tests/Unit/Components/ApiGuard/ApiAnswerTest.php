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
use Sw5CommunitySecurity\Components\ApiGuard\ApiAnswer;

final class ApiAnswerTest extends TestCase
{
    public function testLoginDataIsRemovedAtEveryLevel(): void
    {
        $customer = ['id' => 1, 'email' => 'a@example.org', 'hashPassword' => 'x', 'encoderName' => 'bcrypt', 'sessionId' => 's', 'confirmationKey' => 'k'];

        static::assertSame(['id' => 1, 'email' => 'a@example.org'], ApiAnswer::withoutLoginData($customer));
        static::assertSame(
            [['id' => 7, 'customer' => ['id' => 1, 'email' => 'a@example.org']]],
            ApiAnswer::withoutLoginData([['id' => 7, 'customer' => $customer]]),
        );
    }

    public function testOtherDataStaysUnchanged(): void
    {
        $data = ['id' => 1, 'sessionId' => 'order field', 'details' => [['password' => 'text']]];

        static::assertSame($data, ApiAnswer::withoutLoginData($data));
    }

    public function testTracesAreRemoved(): void
    {
        static::assertSame(
            [['success' => true, 'trace' => 'data'], ['success' => false, 'message' => 'm']],
            ApiAnswer::withoutTraces([['success' => true, 'trace' => 'data'], ['success' => false, 'message' => 'm', 'trace' => '#0']]),
        );
    }

    /**
     * @dataProvider provideConditions
     *
     * @param mixed $conditions
     */
    public function testConditions($conditions, bool $expected): void
    {
        static::assertSame($expected, ApiAnswer::usesLoginData($conditions));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideConditions(): iterable
    {
        yield 'none' => [null, false];
        yield 'harmless' => [[['property' => 'email', 'value' => 'password']], false];
        yield 'property' => [[['property' => 'hashPassword', 'value' => '$2y%']], true];
        yield 'alias' => [[['property' => 'customer.HashPassword', 'value' => 'a%']], true];
        yield 'key' => [['customer.confirmationKey' => 'a%'], true];
        yield 'json' => ['[{"property":"sessionId"}]', true];
        yield 'api key' => [[['property' => 'apiKey', 'value' => 'a%']], true];
        yield 'text' => ['hashPassword', false];
    }
}
