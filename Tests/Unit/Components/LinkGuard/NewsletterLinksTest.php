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
use Sw5CommunitySecurity\Components\LinkGuard\NewsletterLinks;

final class NewsletterLinksTest extends TestCase
{
    public function testLinksGetASignedValue(): void
    {
        $links = new NewsletterLinks('secret');
        $core = NewsletterLinks::coreHash(5, 9);
        $signed = $links->sign(5, 9);
        $url = 'https://shop.example/backend/newsletter/view?campaign=9&mailaddress=5&hash=';

        static::assertSame('<a href="' . $url . $signed . '&sPartner=x">a</a>', $links->rewrite('<a href="' . $url . $core . '&sPartner=x">a</a>'));
        static::assertSame($url . $signed . "\n", $links->rewrite($url . $core . "\n"));
        static::assertSame(
            '?hash=' . $signed . '&amp;mailaddress=5&amp;campaign=9',
            $links->rewrite('?hash=' . $core . '&amp;mailaddress=5&amp;campaign=9'),
        );
    }

    public function testOtherLinksStayUnchanged(): void
    {
        $links = new NewsletterLinks('secret');
        foreach ([
            '?campaign=9&mailaddress=6&hash=' . NewsletterLinks::coreHash(5, 9),
            '?hash=' . NewsletterLinks::coreHash(5, 9),
            '?campaign=9&mailaddress=5&hash=abc',
            'text',
        ] as $text) {
            static::assertSame($text, $links->rewrite($text));
        }
    }

    public function testValidation(): void
    {
        $links = new NewsletterLinks('secret');

        static::assertTrue($links->isValid($links->sign(5, 9), 5, 9));
        static::assertFalse($links->isValid($links->sign(5, 9), 9, 5));
        static::assertFalse($links->isValid(NewsletterLinks::coreHash(5, 9), 5, 9));
        static::assertFalse($links->isValid(null, 5, 9));
        static::assertFalse($links->isValid(['x'], 5, 9));
        static::assertNotSame($links->sign(5, 9), (new NewsletterLinks('other'))->sign(5, 9));
    }
}
