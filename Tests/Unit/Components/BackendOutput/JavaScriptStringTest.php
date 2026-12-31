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

namespace Sw5CommunitySecurity\Tests\Unit\Components\BackendOutput;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\BackendOutput\JavaScriptString;

#[CoversClass(JavaScriptString::class)]
final class JavaScriptStringTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textProvider(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'ordinary name' => ['Jörg Müller', 'Jörg Müller'];
        yield 'apostrophe' => ["O'Brien", 'O\u0027Brien'];
        yield 'quote, backslash, line break' => ["\"\\\n", '\u0022\\\\\n'];
        yield 'markup' => ['</i>&', '\u003C\/i\u003E\u0026'];
        yield 'line separator' => ["\u{2028}", '\u2028'];
        yield 'invalid UTF-8' => ["a\xff", "a\u{FFFD}"];
    }

    #[DataProvider('textProvider')]
    public function testEncode(string $text, string $expected): void
    {
        static::assertSame($expected, JavaScriptString::encode($text));
    }
}
