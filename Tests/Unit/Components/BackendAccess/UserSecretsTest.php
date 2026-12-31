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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\BackendAccess\UserSecrets;

#[CoversClass(UserSecrets::class)]
final class UserSecretsTest extends TestCase
{
    public function testConditionsOnSecretFieldsAreRemoved(): void
    {
        $kept = ['property' => 'name', 'value' => 'password'];
        $entries = [
            ['property' => 'password', 'value' => 'x%'],
            $kept,
            ['property' => 'user.sessionId', 'direction' => 'ASC'],
            'auth.APIKEY' => 'x%',
            'username' => 'x%',
        ];

        static::assertSame([1 => $kept, 'username' => 'x%'], UserSecrets::withoutConditions($entries));
        static::assertSame([], UserSecrets::withoutConditions([]));
    }

    public function testClassNames(): void
    {
        static::assertTrue(UserSecrets::isClassName('Shopware\Models\Article\Article'));
        static::assertTrue(UserSecrets::isClassName('\Shopware\Models\Article\Article'));
        static::assertFalse(UserSecrets::isClassName('Shopware\Models\Article\Article a, Shopware\Models\Tax\Tax'));
        static::assertFalse(UserSecrets::isClassName("Shopware\\Models\\Article\\Article\n"));
        static::assertFalse(UserSecrets::isClassName(''));
    }

    public function testModelOfBackendUsers(): void
    {
        static::assertTrue(UserSecrets::isBackendUser('Shopware\Models\User\User'));
        static::assertTrue(UserSecrets::isBackendUser('\shopware\models\user\user'));
        static::assertFalse(UserSecrets::isBackendUser('Shopware\Models\Attribute\User'));
    }
}
