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

namespace Sw5CommunitySecurity\Components\RequestGuard;

use Composer\InstalledVersions;
use voku\helper\AntiXSS;

/**
 * Shopware 5.7 cleans storefront input with the library voku/anti-xss. If the
 * shop has an older version than the one included here (Lib/anti-xss), the
 * included one is loaded before the input filter needs it. A newer version of
 * the shop is never replaced; Shopware 5.6 does not use the library.
 */
final class FilterLibrary
{
    public const VERSION = '4.1.53';

    private const PACKAGE = 'voku/anti-xss';
    private const FILE = '/Lib/anti-xss/AntiXSS.php';

    public static function load(): bool
    {
        if (class_exists(AntiXSS::class, false) || !self::isOutdated(self::installedVersion())) {
            return false;
        }

        require_once \dirname(__DIR__, 2) . self::FILE;

        return true;
    }

    public static function isOutdated(?string $installed): bool
    {
        return $installed !== null && preg_match('/^\d+\.\d+/', $installed) === 1 && version_compare($installed, self::VERSION, '<');
    }

    private static function installedVersion(): ?string
    {
        // Missing if the shop was installed with Composer 1: version unknown.
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled(self::PACKAGE)) {
            return null;
        }

        return InstalledVersions::getVersion(self::PACKAGE);
    }
}
