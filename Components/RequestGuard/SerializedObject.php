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
 * Recognises PHP's serialization format if it contains objects.
 *
 * Browsers have no reason to send PHP objects. Serialized plain values and
 * lists without objects are not recognised on purpose, some plugins use them.
 *
 * unserialize() reads a value from its first character, so only values that
 * start with an object, or with a list that contains one, count. Ordinary
 * text that merely mentions the format is not affected.
 */
final class SerializedObject
{
    // O: object, C: object with its own format, E: enum (PHP 8.1)
    private const OBJECT = '[OCE]:\+?[0-9]+:"';

    public static function isContainedIn(string $value): bool
    {
        $value = ltrim($value);
        if (!isset($value[1]) || $value[1] !== ':') {
            return false;
        }

        if (preg_match('/^' . self::OBJECT . '/', $value) === 1) {
            return true;
        }

        return preg_match('/^a:\+?[0-9]+:\{/', $value) === 1
            && preg_match('/[;{}]' . self::OBJECT . '/', $value) === 1;
    }
}
