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
 * Restricts identifiers in the checkout to the characters identifiers
 * consist of.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class CheckoutReturnValues
{
    public const RULE = 'identifier';

    /**
     * Only requests with this field are checked.
     */
    public const MARKER = 'expressCheckout';

    private const FIELDS = ['token', 'payerId', 'basketId'];

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array{0: array<array-key, mixed>, 1: array<string, list<string>>} cleaned values and cleared paths with rule
     */
    public static function clean(array $values, string $prefix): array
    {
        $removed = [];
        foreach (self::FIELDS as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || \is_int($value)
                || (\is_string($value) && preg_match('/^[A-Za-z0-9._~-]*$/D', $value) === 1)) {
                continue;
            }
            $values[$field] = null;
            $removed[$prefix . '.' . $field] = [self::RULE];
        }

        return [$values, $removed];
    }
}
