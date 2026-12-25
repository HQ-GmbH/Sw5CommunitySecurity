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

namespace Sw5CommunitySecurity\Components\ApiGuard;

/**
 * Data that REST API answers must not contain: the login data of customers
 * (password hash, encoder, session, confirmation key) and stack traces of
 * failed batch entries. Filters and sortings by login data are refused as
 * well, because their results reveal the values.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ApiAnswer
{
    /**
     * Properties of Shopware\Models\Customer\Customer.
     */
    public const LOGIN_FIELDS = ['hashPassword', 'encoderName', 'sessionId', 'confirmationKey', 'password', 'rawPassword'];

    /**
     * Fields that must not be used to filter or sort, also of backend users.
     */
    private const PROTECTED_CONDITIONS = [
        'hashpassword', 'encodername', 'sessionid', 'confirmationkey', 'password', 'rawpassword', 'apikey', 'encoder',
    ];

    /**
     * Properties only customer records have.
     */
    private const CUSTOMER_MARKERS = ['hashPassword', 'encoderName', 'confirmationKey'];

    private const TRACE = 'trace';

    private const MAX_DEPTH = 32;

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public static function withoutLoginData(array $data, int $depth = 0): array
    {
        foreach (self::CUSTOMER_MARKERS as $marker) {
            if (\array_key_exists($marker, $data)) {
                $data = array_diff_key($data, array_flip(self::LOGIN_FIELDS));
                break;
            }
        }

        foreach ($data as $key => $value) {
            if (\is_array($value)) {
                if ($depth >= self::MAX_DEPTH) {
                    unset($data[$key]);
                    continue;
                }
                $data[$key] = self::withoutLoginData($value, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * Results of batch requests: the core adds the stack trace of an exception.
     *
     * @param array<array-key, mixed> $results
     *
     * @return array<array-key, mixed>
     */
    public static function withoutTraces(array $results): array
    {
        foreach ($results as $key => $result) {
            if (\is_array($result) && ($result['success'] ?? null) === false) {
                unset($result[self::TRACE]);
                $results[$key] = $result;
            }
        }

        return $results;
    }

    /**
     * True if a "filter" or "sort" parameter names a login field, as key or
     * as "property", with or without alias ("customer.hashPassword").
     *
     * @param mixed $conditions
     */
    public static function usesLoginData($conditions, int $depth = 0): bool
    {
        if (\is_string($conditions) && $depth === 0) {
            $conditions = json_decode($conditions, true);
        }
        if (!\is_array($conditions)) {
            return false;
        }
        if ($depth >= self::MAX_DEPTH) {
            return true;
        }

        foreach ($conditions as $key => $value) {
            if (self::isLoginField((string) $key)
                || ($key === 'property' && \is_string($value) && self::isLoginField($value))
                || (\is_array($value) && self::usesLoginData($value, $depth + 1))) {
                return true;
            }
        }

        return false;
    }

    private static function isLoginField(string $property): bool
    {
        $position = strrpos($property, '.');
        $name = strtolower(trim((string) ($position === false ? $property : substr($property, $position + 1))));

        return \in_array($name, self::PROTECTED_CONDITIONS, true);
    }
}
