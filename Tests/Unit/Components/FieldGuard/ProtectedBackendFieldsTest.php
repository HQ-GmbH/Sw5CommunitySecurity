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

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\FieldGuard\ProtectedBackendFields;

final class ProtectedBackendFieldsTest extends TestCase
{
    public function testProductFeedSaveIsGuarded(): void
    {
        static::assertSame(
            ['ownFilter', 'fileName', 'hash'],
            ProtectedBackendFields::forRequest('backend', 'ProductFeed', 'saveFeed'),
        );
    }

    public function testShippingCreateAndUpdateAreGuarded(): void
    {
        static::assertSame(['bindSql', 'calculationSql'], ProtectedBackendFields::forRequest('backend', 'Shipping', 'createDispatch'));
        static::assertSame(['bindSql', 'calculationSql'], ProtectedBackendFields::forRequest('backend', 'Shipping', 'updateDispatch'));
    }

    public function testApiUsersAreGuardedForEveryAction(): void
    {
        static::assertSame(
            ['password', 'encoder', 'sessionId', 'apiKey'],
            ProtectedBackendFields::forRequest('api', 'users', 'put'),
        );
    }

    public function testModuleAndControllerAreCaseInsensitive(): void
    {
        static::assertSame(['date'], ProtectedBackendFields::forRequest('BACKEND', 'partner', 'SAVEPARTNER'));
        static::assertSame(['date'], ProtectedBackendFields::forRequest('backend', 'part-ner', 'save_partner'));
    }

    public function testUnknownRequestIsNotGuarded(): void
    {
        static::assertSame([], ProtectedBackendFields::forRequest('backend', 'ProductFeed', 'getFeeds'));
        static::assertSame([], ProtectedBackendFields::forRequest('backend', 'Article', 'save'));
        static::assertSame([], ProtectedBackendFields::forRequest('frontend', 'checkout', 'addArticle'));
    }
}
