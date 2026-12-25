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

namespace Sw5CommunitySecurity\Tests\Unit\Components\LinkGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\LinkGuard\ConfirmationPurpose;
use Sw5CommunitySecurity\Components\LinkGuard\EmotionVisibility;

final class EmotionVisibilityTest extends TestCase
{
    private const NOW = '2026-06-01 12:00:00';

    /**
     * @dataProvider provideRows
     *
     * @param array<string, mixed> $row
     */
    public function testVisibility(array $row, bool $expected): void
    {
        static::assertSame($expected, EmotionVisibility::isVisible($row, self::NOW));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideRows(): iterable
    {
        yield 'active' => [['active' => '1', 'valid_from' => null, 'valid_to' => null, 'preview_id' => null], true];
        yield 'integer' => [['active' => 1], true];
        yield 'inactive' => [['active' => '0'], false];
        yield 'future' => [['active' => '1', 'valid_from' => '2026-06-01 12:00:01'], false];
        yield 'past' => [['active' => '1', 'valid_to' => '2026-06-01 11:59:59'], false];
        yield 'within' => [['active' => '1', 'valid_from' => '2026-01-01 00:00:00', 'valid_to' => '2026-12-31 00:00:00'], true];
        yield 'preview' => [['active' => '0', 'preview_id' => '4'], true];
        yield 'no preview' => [['active' => '0', 'preview_id' => '0'], false];
    }

    public function testConfirmationPurposes(): void
    {
        static::assertSame([['sConfirmation', 'swNewsletter']], ConfirmationPurpose::forController('Newsletter'));
        static::assertCount(2, ConfirmationPurpose::forController('detail'));
        static::assertSame([], ConfirmationPurpose::forController('index'));
    }
}
