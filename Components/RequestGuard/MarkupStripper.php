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

/**
 * Makes sure that the setting "strip_tags" of Shopware's input filter also
 * holds for the final values. Ordinary text is not changed.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class MarkupStripper
{
    public const RULE = 'markup';

    /**
     * @param array<array-key, mixed> $values
     */
    public static function isNeededFor(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (\is_string($key) && self::strip($key) !== $key) {
                return true;
            }
            if (\is_array($value) ? self::isNeededFor($value) : (\is_string($value) && self::strip($value) !== $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string>            $exemptFields fields of the first level that keep their value (passwords)
     *
     * @return array{0: array<array-key, mixed>, 1: array<string, list<string>>} cleaned values and changed paths with rule
     */
    public static function clean(array $values, string $prefix, array $exemptFields = []): array
    {
        $changed = [];
        $cleaned = [];
        foreach ($values as $key => $value) {
            if (\in_array((string) $key, $exemptFields, true)) {
                $cleaned[$key] = $value;

                continue;
            }

            if (\is_string($key) && self::strip($key) !== $key) {
                // The key itself is markup: dropped, and not used as path (logs never contain content).
                $changed[$prefix . '.[key]'] = [self::RULE];

                continue;
            }

            $path = $prefix . '.' . $key;
            if (\is_array($value)) {
                [$value, $found] = self::clean($value, $path);
                $changed += $found;
            } elseif (\is_string($value)) {
                $stripped = self::strip($value);
                if ($stripped !== $value) {
                    $value = $stripped;
                    $changed[$path] = [self::RULE];
                }
            }
            $cleaned[$key] = $value;
        }

        return [$cleaned, $changed];
    }

    private static function strip(string $value): string
    {
        if (strpos($value, '<') === false) {
            return $value;
        }

        // Removing a tag can join the text around it to a new one; each pass
        // shortens the value, so this ends.
        do {
            $before = $value;
            $value = strip_tags($value);
        } while ($value !== $before);

        return $value;
    }
}
