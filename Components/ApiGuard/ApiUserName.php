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

namespace Sw5CommunitySecurity\Components\ApiGuard;

/**
 * User name from the "Authorization" header of a REST API request.
 *
 * Used to make sure that the loaded account is the one that logged in.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ApiUserName
{
    /**
     * @return string|null null if the header has no readable name
     */
    public static function fromHeader(string $header): ?string
    {
        $parts = explode(' ', trim($header), 2);
        if (\count($parts) !== 2) {
            return null;
        }

        if (strtolower($parts[0]) === 'basic') {
            $decoded = base64_decode($parts[1], true);
            $position = \is_string($decoded) ? strpos($decoded, ':') : false;

            return \is_string($decoded) && $position !== false ? (string) substr($decoded, 0, $position) : null;
        }

        if (strtolower($parts[0]) === 'digest' && preg_match('/\busername="([^"]+)"/', $parts[1], $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Only these names need the comparison; every other name is compared by
     * the database, as before.
     */
    public static function mayMatchOther(string $name): bool
    {
        return strpbrk($name, '_%\\') !== false;
    }

    public static function isSame(string $requested, string $loaded): bool
    {
        return mb_strtolower(rtrim($requested), 'UTF-8') === mb_strtolower(rtrim($loaded), 'UTF-8');
    }
}
