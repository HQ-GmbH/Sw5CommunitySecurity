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

namespace Sw5CommunitySecurity\Components\BackendAccess;

/**
 * Report of phpinfo() without the values of the environment and the request:
 * they can contain passwords of the server and the session of the viewer.
 */
final class PhpInfoReport
{
    /**
     * Sections the Apache module adds independently of the flags of phpinfo().
     */
    private const SECTIONS = 'Apache Environment|HTTP Headers Information|HTTP Request Headers|Environment|PHP Variables';

    private const HIDDEN = '[hidden]';

    public static function create(): string
    {
        ob_start();
        phpinfo(\INFO_ALL & ~\INFO_ENVIRONMENT & ~\INFO_VARIABLES);

        return self::clean((string) ob_get_clean());
    }

    public static function clean(string $html): string
    {
        $clean = preg_replace(
            [
                '~<h2>(?:<a[^>]*>)?(?:' . self::SECTIONS . ')(?:</a>)?</h2>.*?(?=<h[12]|</div>\s*</body>|$)~is',
                // Login data in settings such as session.save_path
                '~\b((?:auth|password|passwd|pass)(?:(?:\[|%5B)[^=<]*)?=)[^&<"\s]+~i',
                '~(//[^/<>@\s:]*:)[^/<>@\s]+(?=@)~',
            ],
            ['', '$1' . self::HIDDEN, '$1' . self::HIDDEN],
            $html,
        );

        return $clean ?? '';
    }
}
