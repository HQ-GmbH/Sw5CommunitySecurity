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
 * Removes fields from the records of a backend response.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ResponseFields
{
    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $fields
     *
     * @return array<array-key, mixed>
     */
    public static function without(array $data, array $fields): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && \in_array($key, $fields, true)) {
                continue;
            }
            $result[$key] = \is_array($value) ? self::without($value, $fields) : $value;
        }

        return $result;
    }
}
