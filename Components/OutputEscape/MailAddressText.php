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
 * Names and addresses in mails contain plain text. The same values are used for
 * the text and the HTML part, so markup is removed instead of encoded.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class MailAddressText
{
    /**
     * Customer data in the order mail: addresses and bank data.
     */
    private const ORDER = ['billingaddress', 'shippingaddress', 'sPaymentTable'];

    /**
     * Customer data in the mails about status, documents and passwords.
     */
    private const CUSTOMERS = ['sUser', 'user'];

    /**
     * Mails that receive the data of the registration form as single variables.
     */
    private const REGISTRATION_MAILS = ['sREGISTERCONFIRMATION', 'sOPTINREGISTER', 'sOPTINREGISTERACCOUNTLESS'];

    private const REGISTRATION_FIELDS = [
        'sMAIL', 'email', 'title', 'firstname', 'lastname', 'company', 'department', 'street', 'zipcode', 'city', 'phone', 'vatId', 'ustid',
        'additionalAddressLine1', 'additionalAddressLine2', 'additional_address_line1', 'additional_address_line2',
    ];

    /**
     * @param array<mixed> $context variables of the mail template
     *
     * @return array<mixed>
     */
    public static function clean(array $context): array
    {
        return self::cleanLists($context, self::ORDER);
    }

    /**
     * @param array<mixed> $context  variables of the mail template
     * @param string       $mailName name of the mail template
     *
     * @return array<mixed>
     */
    public static function cleanCustomer(array $context, string $mailName): array
    {
        $context = self::cleanLists($context, self::CUSTOMERS);
        if (\in_array($mailName, self::REGISTRATION_MAILS, true)) {
            foreach (self::REGISTRATION_FIELDS as $field) {
                if (\is_string($context[$field] ?? null)) {
                    $context[$field] = strip_tags($context[$field]);
                }
            }
        }

        return $context;
    }

    /**
     * @param array<mixed> $context
     * @param list<string> $names
     *
     * @return array<mixed>
     */
    private static function cleanLists(array $context, array $names): array
    {
        foreach ($names as $name) {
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
