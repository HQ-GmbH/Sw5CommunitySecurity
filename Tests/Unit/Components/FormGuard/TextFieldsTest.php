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

namespace Sw5CommunitySecurity\Tests\Unit\Components\FormGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\FormGuard\TextFields;

final class TextFieldsTest extends TestCase
{
    public function testOnlyListsInKnownTextFieldsAreReported(): void
    {
        static::assertSame(['email'], TextFields::lists('Account', ['email' => ['a'], 'password' => 'b', 'other' => ['c']]));
        static::assertSame(['newsletter'], TextFields::lists('newsletter', ['newsletter' => []]));
        static::assertSame(['sNotificationEmail'], TextFields::lists('detail', ['sNotificationEmail' => ['a' => 'b']]));
        static::assertSame([], TextFields::lists('listing', ['email' => ['a']]));
    }
}
