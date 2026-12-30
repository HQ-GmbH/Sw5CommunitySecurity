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

namespace Sw5CommunitySecurity\Tests\Unit\Components\RequestGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\RequestGuard\MarkupStripper;

/**
 * Only harmless markers are used; nothing here is a working attack.
 */
final class MarkupStripperTest extends TestCase
{
    public function testValuesWithoutTagsAreKept(): void
    {
        $input = [
            'sSearch' => 'Schrauben 5 < 10 > 3 & mehr "Zitat"',
            'encoded' => '&lt;b&gt;',
            'number' => 5,
            'empty' => null,
            'list' => ['a', 'b' => ['c' => 'O\'Neil < 3']],
            7 => 'seven',
        ];

        static::assertFalse(MarkupStripper::isNeededFor($input));
        static::assertSame([$input, []], MarkupStripper::clean($input, 'post'));
    }

    public function testTagsAreRemovedOnAllLevels(): void
    {
        $input = ['a' => '<b>eins</b>', 'list' => ['x' => ['<i>zwei</i>']], 'joined' => '<<b>b>drei', 'plain' => 'vier'];

        static::assertTrue(MarkupStripper::isNeededFor($input));
        [$cleaned, $changed] = MarkupStripper::clean($input, 'query');

        static::assertSame(['a' => 'eins', 'list' => ['x' => ['zwei']], 'plain' => 'vier'], array_diff_key($cleaned, ['joined' => true]));
        static::assertFalse(MarkupStripper::isNeededFor($cleaned));
        static::assertSame(['query.a', 'query.list.x.0', 'query.joined'], array_keys($changed));
        static::assertSame([[MarkupStripper::RULE]], array_values(array_unique($changed, \SORT_REGULAR)));
    }

    public function testKeysWithTagsAreDroppedAndNotNamed(): void
    {
        $input = ['<b>marker</b>' => 'x', 'ok' => 'y'];

        static::assertTrue(MarkupStripper::isNeededFor($input));
        static::assertSame([['ok' => 'y'], ['post.[key]' => [MarkupStripper::RULE]]], MarkupStripper::clean($input, 'post'));
    }

    public function testExemptFieldsKeepTheirValueOnTheFirstLevelOnly(): void
    {
        $input = ['password' => 'ab<c>d', 'other' => ['password' => 'ab<c>d']];

        [$cleaned, $changed] = MarkupStripper::clean($input, 'post', ['password']);

        static::assertSame(['password' => 'ab<c>d', 'other' => ['password' => 'abd']], $cleaned);
        static::assertSame(['post.other.password'], array_keys($changed));
    }
}
