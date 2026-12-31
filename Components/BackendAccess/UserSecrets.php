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
 * Login data in the records of users. No backend module needs these fields.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class UserSecrets
{
    public const FIELDS = ['password', 'hashPassword', 'encoder', 'apiKey', 'sessionId'];

    /**
     * Removes conditions and sortings that use one of the fields, in both
     * forms QueryBuilder::addFilter() accepts: rows with "property" and
     * property => value.
     *
     * @param array<array-key, mixed> $entries
     *
     * @return array<array-key, mixed>
     */
    public static function withoutConditions(array $entries): array
    {
        $fields = array_map('strtolower', self::FIELDS);
        foreach ($entries as $key => $entry) {
            $property = \is_array($entry) && isset($entry['property']) ? $entry['property'] : $key;
            $path = \is_string($property) ? explode('.', strtolower($property)) : [];
            if (array_intersect($path, $fields) !== []) {
                unset($entries[$key]);
            }
        }

        return $entries;
    }

    public static function isClassName(string $entity): bool
    {
        return preg_match('/^[a-z_\\\\][a-z0-9_\\\\]*$/Di', $entity) === 1;
    }

    /**
     * Model of the backend users.
     */
    public static function isBackendUser(string $entity): bool
    {
        return strcasecmp(ltrim($entity, '\\'), 'Shopware\Models\User\User') === 0;
    }
}
