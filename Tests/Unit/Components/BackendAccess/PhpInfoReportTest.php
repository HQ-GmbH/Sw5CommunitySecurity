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
use Sw5CommunitySecurity\Components\BackendAccess\PhpInfoReport;

final class PhpInfoReportTest extends TestCase
{
    public function testSectionsWithValuesOfServerAndRequestAreRemoved(): void
    {
        $html = '<h2><a name="module_core">Core</a></h2><table><tr><td>memory_limit</td></tr></table>'
            . '<h2>Apache Environment</h2><table><tr><td>MARKER_ONE</td></tr></table>'
            . '<h2>HTTP Headers Information</h2><table><tr><td>MARKER_TWO</td></tr></table>'
            . '<h2>curl</h2><table><tr><td>enabled</td></tr></table>'
            . '<h2>Environment</h2><table><tr><td>MARKER_THREE</td></tr></table></div></body></html>';

        $clean = PhpInfoReport::clean($html);

        static::assertStringNotContainsString('MARKER', $clean);
        static::assertStringContainsString('memory_limit', $clean);
        static::assertStringContainsString('<h2>curl</h2><table><tr><td>enabled</td></tr></table></div></body></html>', $clean);
    }

    public function testLoginDataInSettingsIsHidden(): void
    {
        static::assertSame(
            '<td>tcp://127.0.0.1:6379?auth=[hidden]&amp;database=2</td><td>tcp://x?auth[pass]=[hidden]</td><td>redis://user:[hidden]@host</td>',
            PhpInfoReport::clean('<td>tcp://127.0.0.1:6379?auth=MARKER&amp;database=2</td><td>tcp://x?auth[pass]=MARKER</td><td>redis://user:MARKER@host</td>'),
        );
    }

    public function testReportContainsNoEnvironment(): void
    {
        putenv('SW5CS_MARKER=sw5cs-environment-marker');

        try {
            $report = PhpInfoReport::create();
        } finally {
            putenv('SW5CS_MARKER');
        }

        static::assertStringContainsString(\PHP_VERSION, $report);
        static::assertStringNotContainsString('sw5cs-environment-marker', $report);
    }
}
