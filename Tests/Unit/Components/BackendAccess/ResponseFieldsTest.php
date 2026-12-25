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
use Sw5CommunitySecurity\Components\BackendAccess\ResponseFields;

final class ResponseFieldsTest extends TestCase
{
    public function testFieldsAreRemovedOnEveryLevel(): void
    {
        static::assertSame(
            [['id' => 1, 'name' => 'bindSql', 'children' => [['id' => 2]]], 'bindSql'],
            ResponseFields::without(
                [['id' => 1, 'name' => 'bindSql', 'bindSql' => '1', 'children' => [['id' => 2, 'calculationSql' => null]]], 'bindSql'],
                ['bindSql', 'calculationSql'],
            ),
        );
    }
}
