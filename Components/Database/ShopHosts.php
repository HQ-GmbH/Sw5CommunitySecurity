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

namespace Sw5CommunitySecurity\Components\Database;

use Throwable;

/**
 * Domains of all shops of the installation, including their aliases
 * (s_core_shops, columns "host" and "hosts").
 */
final class ShopHosts
{
    /**
     * @readonly
     */
    private RowReader $rows;

    public function __construct(RowReader $rows)
    {
        $this->rows = $rows;
    }

    /**
     * @return list<string> optionally with a port
     */
    public function all(): array
    {
        try {
            $rows = $this->rows->fetchAll('SELECT host, hosts FROM s_core_shops');
        } catch (Throwable $e) {
            return [];
        }

        $hosts = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                foreach (\is_string($value) ? explode("\n", $value) : [] as $host) {
                    if (trim($host) !== '') {
                        $hosts[] = trim($host);
                    }
                }
            }
        }

        return $hosts;
    }
}
