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

namespace Sw5CommunitySecurity\Components\NumberRange;

/**
 * Decides which number is stored when a number range is saved in the backend
 * while orders may have used numbers since the form was opened.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class NumberChange
{
    /**
     * Field with the number the form was opened with
     * (Resources/views/backend/sw5cs_number_range/model.js).
     */
    public const LOADED_FIELD = 'sw5csLoadedNumber';

    /**
     * @param int         $current   number stored now
     * @param string|null $submitted number of the form
     * @param string|null $loaded    number the form was opened with, null if unknown
     *
     * @return int|null number to store, null if the change must be rejected
     */
    public static function resolve(int $current, ?string $submitted, ?string $loaded): ?int
    {
        if ($submitted === null || $submitted === $loaded) {
            return $current;
        }

        if (preg_match('/^\d+$/', $submitted) !== 1) {
            return null;
        }

        // A lower number would be used twice, unless it was set knowing the current one.
        $number = (int) $submitted;

        return $number >= $current || $loaded === (string) $current ? $number : null;
    }
}
