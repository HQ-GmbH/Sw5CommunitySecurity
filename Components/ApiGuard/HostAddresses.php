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
 * All IP addresses of a host name. Names are resolved by the system for IPv4
 * (as PHP does when it opens an address) and by DNS for IPv6.
 */
final class HostAddresses
{
    /**
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host);
        $addresses = \is_array($addresses) ? $addresses : [];

        // Suppressed warning: a failed query is the same as no record.
        $records = @dns_get_record($host, \DNS_AAAA);
        foreach (\is_array($records) ? $records : [] as $record) {
            if (\is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }
}
