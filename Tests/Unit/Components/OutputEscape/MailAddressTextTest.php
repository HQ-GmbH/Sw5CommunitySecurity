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

namespace Sw5CommunitySecurity\Tests\Unit\Components\OutputEscape;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\OutputEscape\MailAddressText;

final class MailAddressTextTest extends TestCase
{
    public function testMarkupIsRemovedFromAddressesOnly(): void
    {
        $context = [
            'billingaddress' => ['company' => 'A & B <b>GmbH</b>', 'id' => 5, 'phone' => null, 'attributes' => ['text1' => '<i>x</i>']],
            'shippingaddress' => ['firstname' => 'Jörg'],
            'sPaymentTable' => ['bankholder' => 'Jörg <b>Muster</b>', 'account' => '123'],
            'sOrderDetails' => [['articlename' => '<b>Name</b>']],
        ];

        static::assertSame([
            'billingaddress' => ['company' => 'A & B GmbH', 'id' => 5, 'phone' => null, 'attributes' => ['text1' => 'x']],
            'shippingaddress' => ['firstname' => 'Jörg'],
            'sPaymentTable' => ['bankholder' => 'Jörg Muster', 'account' => '123'],
            'sOrderDetails' => [['articlename' => '<b>Name</b>']],
        ], MailAddressText::clean($context));
    }

    public function testMissingAddressesAreIgnored(): void
    {
        static::assertSame(['billingaddress' => null], MailAddressText::clean(['billingaddress' => null]));
    }

    public function testCustomerDataInOtherMails(): void
    {
        $context = ['sUser' => ['billing_firstname' => '<b>Eva</b>'], 'firstname' => 'Eva <b>M.</b>', 'title' => 'A & B', 'sShop' => '<b>Shop</b>'];

        static::assertSame(['sUser' => ['billing_firstname' => 'Eva']] + $context, MailAddressText::cleanCustomer($context, 'sORDERSTATEMAIL1'));
        static::assertSame(
            ['sUser' => ['billing_firstname' => 'Eva'], 'firstname' => 'Eva M.', 'title' => 'A & B', 'sShop' => '<b>Shop</b>'],
            MailAddressText::cleanCustomer($context, 'sREGISTERCONFIRMATION'),
        );
    }
}
