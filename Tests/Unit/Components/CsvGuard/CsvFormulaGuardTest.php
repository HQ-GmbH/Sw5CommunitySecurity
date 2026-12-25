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

namespace Sw5CommunitySecurity\Tests\Unit\Components\CsvGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\CsvGuard\CsvFormulaGuard;

final class CsvFormulaGuardTest extends TestCase
{
    /**
     * @dataProvider provideCells
     */
    public function testCells(string $value, string $expected): void
    {
        static::assertSame($expected, CsvFormulaGuard::cell($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCells(): iterable
    {
        yield 'formula' => ['=1+1', "'=1+1"];
        yield 'at' => ['@name', "'@name"];
        yield 'minus text' => ['-a', "'-a"];
        yield 'after a tab' => ["\t=1", "'\t=1"];
        yield 'negative number' => ['-12.50', '-12.50'];
        yield 'thousands' => ['-1.234,50 %', '-1.234,50 %'];
        yield 'calculation' => ['-1+1', "'-1+1"];
        yield 'text' => ['a=b', 'a=b'];
        yield 'empty' => ['', ''];
    }

    public function testCompleteText(): void
    {
        $csv = "\xEF\xBB\xBFname;value\n\"=1+1\";-5\n\"a;b\";\"with \"\"quotes\"\"\"\n";

        static::assertSame("\xEF\xBB\xBFname;value\n'=1+1;-5\n\"a;b\";\"with \"\"quotes\"\"\"\n", CsvFormulaGuard::text($csv));
        static::assertSame('', CsvFormulaGuard::text(''));
    }
}
