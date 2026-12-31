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

namespace Sw5CommunitySecurity\Tests\Unit\Components\FieldGuard;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\FieldGuard\OwnRightFields;

#[CoversClass(OwnRightFields::class)]
final class OwnRightFieldsTest extends TestCase
{
    /**
     * @param array{0: string, 1: string, 2: string}|null $expected
     */
    #[DataProvider('routes')]
    public function testRoute(string $controller, string $action, ?array $expected): void
    {
        static::assertSame($expected, OwnRightFields::forRequest($controller, $action));
    }

    /**
     * @return iterable<array{string, string, array{0: string, 1: string, 2: string}|null}>
     */
    public static function routes(): iterable
    {
        yield ['Voucher', 'saveVoucher', ['codes', 'voucher', 'generate']];
        yield ['Blog', 'saveBlogArticle', ['comments', 'blog', 'comments']];
        yield ['Blog', 'getList', null];
        yield ['Article', 'save', ['votes', 'vote', 'accept']];
        yield ['Article', 'delete', null];
    }

    public function testKeysInAnySpelling(): void
    {
        static::assertSame(['codes', 'Codes'], OwnRightFields::keys(['codes' => [], 'Codes' => null, 'code' => 1, 0 => 'codes'], 'codes'));
    }
}
