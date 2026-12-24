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

namespace Sw5CommunitySecurity\Tests\Unit\Components\PageCache;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\PageCache\ParameterCookies;

final class ParameterCookiesTest extends TestCase
{
    public function testRemovesCookiesNamedLikeParameters(): void
    {
        static::assertSame(
            ['sSort', 'sPerPage', 'sFilterProperties', '__cache', 'priceMax'],
            ParameterCookies::toRemove(['sSort', 'sPerPage', 'sFilterProperties', '__cache', 'priceMax']),
        );
    }

    public function testKeepsShopwareAndOtherCookies(): void
    {
        static::assertSame([], ParameterCookies::toRemove([
            'session-1', 'nocache', 'slt', 'x-cache-context-hash', 'x-ua-device', 'sUniqueID', 'cookiePreferences',
            'allowCookie', 'cookieDeclined', 'partner', 'sPartner', 'currency', 'shop', '__csrf_token-1', 0, 'SSORT',
        ]));
    }
}
