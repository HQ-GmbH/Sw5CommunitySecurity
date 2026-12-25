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

namespace Sw5CommunitySecurity\Components\OutputEscape;

/**
 * Addresses in the order mail contain plain text. The same values are used for
 * the text and the HTML part, so markup is removed instead of encoded.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class MailAddressText
{
    private const ADDRESSES = ['billingaddress', 'shippingaddress'];

    /**
     * @param array<mixed> $context variables of the mail template
     *
     * @return array<mixed>
     */
    public static function clean(array $context): array
    {
        foreach (self::ADDRESSES as $name) {
            if (\is_array($context[$name] ?? null)) {
                $context[$name] = self::withoutTags($context[$name]);
            }
        }

        return $context;
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function withoutTags(array $values): array
    {
        foreach ($values as $key => $value) {
            if (\is_array($value)) {
                $values[$key] = self::withoutTags($value);
            } elseif (\is_string($value)) {
                $values[$key] = strip_tags($value);
            }
        }

        return $values;
    }
}
