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
use Sw5CommunitySecurity\Components\BackendAccess\SnippetSorting;

final class SnippetSortingTest extends TestCase
{
    public function testColumnsOfTheListAreKept(): void
    {
        $sorting = [['property' => 'defaultValue', 'direction' => 'DESC'], ['property' => 'name', 'direction' => 'ASC']];

        static::assertSame($sorting, SnippetSorting::clean($sorting));
        static::assertSame([['property' => 'name', 'direction' => 'DESC']], SnippetSorting::clean([['property' => 'name', 'direction' => 'desc']]));
    }

    public function testOtherEntriesAreDropped(): void
    {
        static::assertSame([], SnippetSorting::clean([
            ['property' => 'length(name)', 'direction' => 'ASC'],
            ['property' => 'name, value'],
            ['property' => ['name']],
            ['property' => 0],
            ['direction' => 'ASC'],
            'name',
        ]));
        static::assertSame([], SnippetSorting::clean(null));
        static::assertSame([], SnippetSorting::clean('name'));
    }

    public function testUnknownDirectionIsAscending(): void
    {
        foreach (['ASC, value', null, ['DESC'], ''] as $direction) {
            static::assertSame([['property' => 'name', 'direction' => 'ASC']], SnippetSorting::clean([['property' => 'name', 'direction' => $direction]]));
        }
    }
}
