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

namespace Sw5CommunitySecurity\Components\FieldGuard;

/**
 * Compares controller and action names the way the dispatcher resolves them:
 * without regard to case, and ignoring every character other than letters and
 * digits (engine/Shopware/Components/DispatchFormatHelper.php).
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class RouteName
{
    public static function normalize(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }

    /**
     * True if the name contains characters the dispatcher drops, but that
     * comparisons in the core do not.
     */
    public static function hasIgnoredCharacters(string $name): bool
    {
        return preg_match('/[^A-Za-z0-9_]/', $name) === 1;
    }
}
