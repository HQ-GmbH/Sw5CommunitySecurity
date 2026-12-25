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

namespace Sw5CommunitySecurity\Tests\Unit\Components\OutputEscape;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\OutputEscape\SelectOptions;

final class SelectOptionsTest extends TestCase
{
    public function testLabelAndEntriesAreEncoded(): void
    {
        static::assertSame(
            '<select id="a"><option selected="selected" disabled="disabled" value="">&lt;i&gt;Subject&lt;/i&gt;%*%</option><option>A &amp; B</option><option selected>&lt;b&gt;C&lt;/b&gt;</option></select>',
            SelectOptions::encode(
                '<select id="a"><option selected="selected" disabled="disabled" value=""><i>Subject</i>%*%</option><option>A & B</option><option selected><b>C</b></option></select>',
                '<i>Subject</i>',
                'A & B;<b>C</b>',
            ),
        );
    }

    public function testMarkupThatClosesTheEntry(): void
    {
        $value = 'x</option><option>y<img src=z>';
        static::assertSame(
            '<option>' . htmlspecialchars($value) . '</option>',
            SelectOptions::encode('<option>' . $value . '</option>', '', $value . ';y<img src=z>'),
        );
    }

    public function testPlainTextStaysUnchanged(): void
    {
        $html = '<select><option value="">Subject</option><option>One</option></select>';
        static::assertSame($html, SelectOptions::encode($html, 'Subject', 'One;Two'));
    }
}
