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

namespace Sw5CommunitySecurity\Components\UploadGuard;

/**
 * Structure of an entry in $_FILES.
 */
final class UploadEntry
{
    private const KEYS = ['error', 'name', 'size', 'tmp_name', 'type'];

    /**
     * PHP always writes all keys, either each with one value or each with a list.
     *
     * @param mixed $entry
     */
    public static function isComplete($entry): bool
    {
        if (!\is_array($entry)) {
            return false;
        }

        $lists = 0;
        foreach (self::KEYS as $key) {
            if (!\array_key_exists($key, $entry)) {
                return false;
            }
            $lists += \is_array($entry[$key]) ? 1 : 0;
        }

        return $lists === 0 || $lists === \count(self::KEYS);
    }
}
