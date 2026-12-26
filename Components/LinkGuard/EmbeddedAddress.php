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

namespace Sw5CommunitySecurity\Components\LinkGuard;

/**
 * Address of an embedded payment page. Shopware always appends the session id
 * of the customer; pages of the shop may need it, other servers do not get it.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class EmbeddedAddress
{
    /**
     * @param list<string> $shopHosts domains of the shop, optionally with a port
     */
    public static function withoutForeignSession(string $address, array $shopHosts): string
    {
        return self::isShopPage($address, $shopHosts)
            ? $address
            : (string) preg_replace('~(?<=[?&])sCoreId=[^&#]*&?~', '', $address);
    }

    /**
     * @param list<string> $shopHosts
     */
    private static function isShopPage(string $address, array $shopHosts): bool
    {
        // Browsers ignore white space at the start and read "\" like "/".
        $address = str_replace('\\', '/', (string) preg_replace('/^[\x00-\x20]+|[\t\r\n]+/', '', $address));
        if (preg_match('~^(?:[a-z][a-z0-9+.\-]*:|//)~i', $address) !== 1) {
            return true;
        }

        $host = parse_url($address, \PHP_URL_HOST);
        if (!\is_string($host) || $host === '') {
            return false;
        }

        foreach ($shopHosts as $shopHost) {
            if (strcasecmp((string) preg_replace('/:\d+$/', '', $shopHost), $host) === 0) {
                return true;
            }
        }

        return false;
    }
}
