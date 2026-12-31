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
 * Names that Shopware stores and later uses as table, column or file name.
 */
final class StoredNames
{
    private const TABLE_PATTERN = '/^[A-Za-z0-9_$]+(?:\.[A-Za-z0-9_$]+)?$/D';
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_]{1,64}$/D';

    public static function isTable(string $name): bool
    {
        return preg_match(self::TABLE_PATTERN, $name) === 1;
    }

    public static function isIdentifier(string $name): bool
    {
        return preg_match(self::IDENTIFIER_PATTERN, $name) === 1;
    }

    /**
     * File name relative to its folder; subfolders remain possible.
     */
    public static function isRelativeFile(string $name): bool
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            return false;
        }
        $name = str_replace('\\', '/', $name);

        return strncmp($name, '/', 1) !== 0 && !\in_array('..', explode('/', $name), true);
    }

    /**
     * Definition of a content type as sent by the backend module.
     *
     * @param array<array-key, mixed> $definition
     */
    public static function hasValidContentTypeNames(array $definition): bool
    {
        $names = [$definition['internalName'] ?? null];
        $fields = $definition['fields'] ?? null;
        foreach (\is_array($fields) ? $fields : [] as $field) {
            $names[] = \is_array($field) ? $field['name'] ?? null : null;
        }

        foreach ($names as $name) {
            // Shopware itself handles missing names.
            if ($name === null || $name === '') {
                continue;
            }
            if (!\is_scalar($name) || !self::isIdentifier((string) $name)) {
                return false;
            }
        }

        return true;
    }
}
