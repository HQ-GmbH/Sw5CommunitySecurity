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

namespace Sw5CommunitySecurity\Tests\Unit\Components\BackendAccess;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\BackendAccess\MailExampleData;

final class MailExampleDataTest extends TestCase
{
    public function testValuesAreReplacedAndTheStructureStays(): void
    {
        $context = [
            'sShop' => 'Demo shop',
            'sUser' => ['firstname' => 'Erika', 'email' => 'erika@example.org', 'birthday' => '1980-02-03', 'newsletter' => '0', 'zipcode' => '12345'],
            'sOrderDay' => '2026-12-24 10:11:12',
            'sAmount' => '1.234,56 EUR',
            'price' => '19,99',
            'net' => 19.99,
            'sOrderNumber' => 20001,
            'sDispatch' => null,
            'isNew' => true,
            'sLink' => 'https://shop.example.org/account/resetPassword/hash/abc',
            'positions' => [['articlename' => 'Product', 'quantity' => 3], ['articlename' => '', 'quantity' => 1]],
        ];

        static::assertSame([
            'sShop' => 'Demo shop',
            'sUser' => ['firstname' => '[firstname]', 'email' => 'example@example.com', 'birthday' => '2026-01-01', 'newsletter' => '0', 'zipcode' => '1'],
            'sOrderDay' => '2026-01-01 00:00:00',
            'sAmount' => '[sAmount]',
            'price' => '1,00',
            'net' => 1.0,
            'sOrderNumber' => 1,
            'sDispatch' => null,
            'isNew' => true,
            'sLink' => 'https://www.example.com/',
            'positions' => [['articlename' => '[articlename]', 'quantity' => 1], ['articlename' => '', 'quantity' => 1]],
        ], MailExampleData::from($context));
    }

    public function testListsUseTheNameOfTheList(): void
    {
        static::assertSame(['codes' => ['[codes]', '[codes]']], MailExampleData::from(['codes' => ['abc', 'def']]));
    }
}
