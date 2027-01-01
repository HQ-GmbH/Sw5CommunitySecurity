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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\BackendAccess\EntityRights;

#[CoversClass(EntityRights::class)]
final class EntityRightsTest extends TestCase
{
    /**
     * @return iterable<array{string, string|null}>
     */
    public static function entities(): iterable
    {
        yield ['Shopware\Models\Customer\Customer', 'customer'];
        yield ['\shopware\models\CUSTOMER\Address', 'customer'];
        yield ['Shopware\Models\Attribute\CustomerAddress', 'customer'];
        yield ['Shopware\Models\CustomerStream\Mapping', 'customer'];
        yield ['Shopware\Models\Order\Document\Document', 'order'];
        yield ['Shopware\Models\User\User', 'usermanager'];
        yield ['Shopware\Models\Config\Value', 'config'];
        yield ['Shopware\Models\Article\EsdSerial', 'article'];

        yield ['Shopware\Models\Customer\Group', null];
        yield ['Shopware\Models\CustomerStream\CustomerStream', null];
        yield ['Shopware\Models\Order\Status', null];
        yield ['Shopware\Models\Article\Article', null];
        yield ['Shopware\Models\Shop\Shop', null];
        yield ['ExamplePlugin\Models\Customer\Customer', null];
        yield ['content_types', null];
        yield ['', null];
    }

    #[DataProvider('entities')]
    public function testForEntity(string $entity, ?string $resource): void
    {
        $rights = EntityRights::forEntity($entity);

        static::assertSame($resource, $rights === [] ? null : $rights[0][0]);
    }

    /**
     * @return iterable<array{mixed, list<int>}>
     */
    public static function selectedIds(): iterable
    {
        yield ['[5]', [5]];
        yield ['["5","7",5]', [5, 7]];
        yield ['5', [5]];
        yield [[5, '7'], [5, 7]];
        yield [null, []];
        yield ['', []];
        yield ['[]', []];
        yield ['["<b>",0,-1,1.5,[5],null,"5\n"]', []];
    }

    /**
     * @param mixed     $ids
     * @param list<int> $expected
     */
    #[DataProvider('selectedIds')]
    public function testPlaceholdersRepeatOnlyTheIds($ids, array $expected): void
    {
        $entries = EntityRights::placeholders($ids);

        static::assertSame($expected, array_column($entries, 'id'));
        foreach ($entries as $entry) {
            static::assertSame(['id', 'label', 'name', 'number', 'articleNumber', 'company'], array_keys($entry));
            static::assertSame('#' . $entry['id'], $entry['name']);
        }
    }
}
