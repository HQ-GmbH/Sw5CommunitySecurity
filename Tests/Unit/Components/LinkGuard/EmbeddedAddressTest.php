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

namespace Sw5CommunitySecurity\Tests\Unit\Components\LinkGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\LinkGuard\EmbeddedAddress;

final class EmbeddedAddressTest extends TestCase
{
    private const HOSTS = ['shop.example', 'www.shop.example:8080'];

    /**
     * @dataProvider provideShopPages
     */
    public function testPagesOfTheShopStayUnchanged(string $address): void
    {
        static::assertSame($address, EmbeddedAddress::withoutForeignSession($address, self::HOSTS));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideShopPages(): iterable
    {
        yield 'relative path' => ['engine/connectors/pay/form.php?sCoreId=abc&sAGB=1'];
        yield 'path with an address as parameter' => ['pay/form.php?back=https://other.example/?sCoreId=abc'];
        yield 'domain of the shop' => ['https://shop.example/pay?sCoreId=abc&sAGB=1'];
        yield 'alias with a port, other case' => ['http://WWW.shop.example:8080/pay?sCoreId=abc'];
    }

    /**
     * @dataProvider provideForeignPages
     */
    public function testOtherServersGetNoSessionId(string $expected, string $address): void
    {
        static::assertSame($expected, EmbeddedAddress::withoutForeignSession($address, self::HOSTS));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideForeignPages(): iterable
    {
        yield 'as built by Shopware' => ['https://pay.example/form?sAGB=1&__basket_signature=x', 'https://pay.example/form?sCoreId=abc&sAGB=1&__basket_signature=x'];
        yield 'address with own parameters' => ['https://pay.example/form?id=7?sAGB=1', 'https://pay.example/form?id=7?sCoreId=abc&sAGB=1'];
        yield 'last parameter' => ['https://pay.example/form?', 'https://pay.example/form?sCoreId=abc'];
        yield 'similar domain' => ['https://shop.example.pay.example/?sAGB=1', 'https://shop.example.pay.example/?sCoreId=abc&sAGB=1'];
        yield 'shop as user name' => ['https://shop.example@pay.example/?sAGB=1', 'https://shop.example@pay.example/?sCoreId=abc&sAGB=1'];
        yield 'without scheme' => ['//pay.example/?sAGB=1', '//pay.example/?sCoreId=abc&sAGB=1'];
        yield 'backslashes' => ['\\\\pay.example/?sAGB=1', '\\\\pay.example/?sCoreId=abc&sAGB=1'];
        yield 'space at the start' => [' https://pay.example/?sAGB=1', ' https://pay.example/?sCoreId=abc&sAGB=1'];
    }
}
