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
 * Sorting of the snippet list in the backend: only the columns of the list
 * and a direction. Other entries are dropped, Shopware then uses its default.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class SnippetSorting
{
    /**
     * Columns of the list (Controllers/Backend/Snippet.php, getSnippetsAction).
     */
    private const COLUMNS = ['id', 'namespace', 'name', 'value', 'defaultValue', 'shopId', 'localeId'];

    private const DIRECTIONS = ['ASC', 'DESC'];

    /**
     * @param mixed $sorting
     *
     * @return list<array{property: string, direction: string}>
     */
    public static function clean($sorting): array
    {
        $clean = [];
        foreach (\is_array($sorting) ? $sorting : [] as $entry) {
            if (!\is_array($entry) || !\in_array($entry['property'] ?? null, self::COLUMNS, true)) {
                continue;
            }
            $direction = $entry['direction'] ?? null;
            $direction = \is_string($direction) ? strtoupper($direction) : '';
            $clean[] = [
                'property' => $entry['property'],
                'direction' => \in_array($direction, self::DIRECTIONS, true) ? $direction : 'ASC',
            ];
        }

        return $clean;
    }
}
