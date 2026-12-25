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
use Sw5CommunitySecurity\Components\FieldGuard\CanonicalFieldGuard;

/**
 * Only harmless markers are used; nothing here is a working attack.
 */
final class CanonicalFieldGuardTest extends TestCase
{
    public function testCanonicalSpellingIsKept(): void
    {
        $guard = new CanonicalFieldGuard(['ownFilter', 'fileName']);

        static::assertSame([], $guard->disguisedKeys(['ownFilter' => 'x', 'fileName' => 'y', 'name' => 'z']));
    }

    public function testDifferentCaseIsReported(): void
    {
        $guard = new CanonicalFieldGuard(['ownFilter', 'bindSql']);

        static::assertSame(
            ['OwnFilter', 'OWNFILTER', 'ownfilter', 'BINDSQL'],
            $guard->disguisedKeys([
                'OwnFilter' => '1',
                'OWNFILTER' => '1',
                'ownfilter' => '1',
                'BINDSQL' => '1',
                'name' => 'x',
            ]),
        );
    }

    public function testCanonicalAndDisguisedTogetherReportsOnlyTheDisguised(): void
    {
        $guard = new CanonicalFieldGuard(['password']);

        static::assertSame(['Password'], $guard->disguisedKeys(['password' => 'a', 'Password' => 'b']));
    }

    public function testUnderscoreAndHyphenAreNotReported(): void
    {
        // These spellings do not reach the setter (setOwn_filter does not
        // exist), so they are no bypass and are left in place.
        $guard = new CanonicalFieldGuard(['ownFilter']);

        static::assertSame([], $guard->disguisedKeys(['own_filter' => '1', 'own-filter' => '1']));
    }

    public function testNonStringKeysAreIgnored(): void
    {
        $guard = new CanonicalFieldGuard(['hash']);

        static::assertSame([], $guard->disguisedKeys([0 => 'x', 1 => 'y']));
    }

    public function testEmptyFieldListReportsNothing(): void
    {
        $guard = new CanonicalFieldGuard([]);

        static::assertSame([], $guard->disguisedKeys(['Password' => 'x']));
    }

    public function testCleanCoversRowsOfABatchRequest(): void
    {
        $guard = new CanonicalFieldGuard(['password']);
        $rows = [['password' => 'a', 'Password' => 'b'], ['name' => 'c']];

        static::assertSame([[['password' => 'a'], ['name' => 'c']], ['Password']], $guard->clean($rows, true));
        static::assertSame([$rows, []], $guard->clean($rows));
    }
}
