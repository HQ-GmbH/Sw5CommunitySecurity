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

namespace Sw5CommunitySecurity\Components\BackendAccess;

/**
 * Replaces the variables Shopware stores with a mail template (those of the
 * last mail sent) with example values. Names, nesting and the kind of the
 * values stay, so the list of variables and the preview keep working.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class MailExampleData
{
    /**
     * Values of the shop, not of a customer.
     */
    private const SHOP_VALUES = ['sShop', 'sShopURL', 'sConfig', 'theme'];

    private const URL = 'https://www.example.com/';
    private const MAIL_ADDRESS = 'example@example.com';
    private const DATE = '2026-01-01 00:00:00';

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    public static function from(array $context): array
    {
        $result = [];
        foreach ($context as $name => $value) {
            $result[$name] = \in_array($name, self::SHOP_VALUES, true) ? $value : self::example((string) $name, $value);
        }

        return $result;
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private static function example(string $name, $value)
    {
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $key => $entry) {
                $result[$key] = self::example(\is_int($key) ? $name : $key, $entry);
            }

            return $result;
        }
        if ($value === null || \is_bool($value)) {
            return $value;
        }
        if (\is_int($value)) {
            // 0 and 1 are used as switches.
            return $value === 0 ? 0 : 1;
        }
        if (\is_float($value)) {
            return 1.0;
        }

        return \is_string($value) ? self::exampleText($name, $value) : null;
    }

    private static function exampleText(string $name, string $value): string
    {
        $text = trim($value);
        if ($text === '' || $text === '0' || $text === '1') {
            return $value;
        }
        if (preg_match('/^-?\d+$/D', $text) === 1) {
            return '1';
        }
        if (preg_match('/^-?[\d.,]*\d([.,])\d+$/D', $text, $match) === 1) {
            return '1' . $match[1] . '00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?.*)?$/D', $text) === 1) {
            return (string) substr(self::DATE, 0, min(\strlen($text), \strlen(self::DATE)));
        }
        if (preg_match('~^(?:[a-z][a-z0-9+.\-]*:)?//~i', $text) === 1) {
            return self::URL;
        }
        if (strpos($text, '@') !== false && strpos($text, ' ') === false) {
            return self::MAIL_ADDRESS;
        }

        return '[' . $name . ']';
    }
}
