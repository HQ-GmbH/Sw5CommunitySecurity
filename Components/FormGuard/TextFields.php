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

namespace Sw5CommunitySecurity\Components\FormGuard;

/**
 * Form fields of the storefront that contain one text. Shopware passes them to
 * text functions without checking the type, so a list ends in an error.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class TextFields
{
    /**
     * Controller => fields
     */
    private const FIELDS = [
        'account' => ['email', 'password', 'passwordMD5'],
        'register' => ['email', 'password', 'passwordMD5'],
        'newsletter' => ['newsletter', 'salutation', 'title', 'firstname', 'lastname', 'street', 'zipcode', 'city'],
        'detail' => ['sNotificationEmail', 'notifyOrdernumber'],
    ];

    /**
     * Names of the fields that contain a list although they are a text.
     *
     * @param array<array-key, mixed> $values submitted values
     *
     * @return list<string>
     */
    public static function lists(string $controller, array $values): array
    {
        $lists = [];
        foreach (self::FIELDS[strtolower($controller)] ?? [] as $field) {
            if (\is_array($values[$field] ?? null)) {
                $lists[] = $field;
            }
        }

        return $lists;
    }
}
