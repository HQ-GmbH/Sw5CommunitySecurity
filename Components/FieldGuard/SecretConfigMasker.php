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

namespace Sw5CommunitySecurity\Components\FieldGuard;

/**
 * Decides which configuration elements hold a secret and blanks their stored
 * values in the array that Config::getFormAction() returns.
 *
 * Shopware returns the saved values of every configuration element to any role
 * with the right 'config' read (Config::getFormAction(),
 * engine/Shopware/Controllers/Backend/Config.php). Among them are SMTP and API
 * passwords and keys. An element is treated as secret when its type is
 * 'password' or its name contains a secret word (see SECRET_WORDS); the type 'boolean'/'checkbox' is never secret, so names
 * such as 'accountPasswordCheck' stay visible.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class SecretConfigMasker
{
    private const SECRET_WORDS = ['password', 'passwort', 'secret', 'token', 'passphrase', 'apikey', 'accesskey', 'privatekey', 'secretkey'];

    private const NEVER_SECRET_TYPES = ['boolean', 'checkbox', 'select', 'combo', 'number'];

    /**
     * Blanks the value of every secret element in a getForm result. The
     * structure is left intact; only the stored values are replaced with null.
     *
     * @param array<array-key, mixed> $form the 'data' node of the getForm result
     *
     * @return array{0: array<array-key, mixed>, 1: list<string>} masked form and the names of the masked elements
     */
    public function mask(array $form): array
    {
        if (!isset($form['elements']) || !\is_array($form['elements'])) {
            return [$form, []];
        }

        $masked = [];
        foreach ($form['elements'] as $index => $element) {
            if (!\is_array($element) || !self::isSecret($element)) {
                continue;
            }

            if (isset($element['values']) && \is_array($element['values'])) {
                foreach (array_keys($element['values']) as $valueIndex) {
                    if (\is_array($element['values'][$valueIndex]) && \array_key_exists('value', $element['values'][$valueIndex])) {
                        $element['values'][$valueIndex]['value'] = null;
                    }
                }
            }
            if (\array_key_exists('value', $element)) {
                $element['value'] = null;
            }

            $form['elements'][$index] = $element;
            $name = $element['name'] ?? null;
            if (\is_string($name)) {
                $masked[] = $name;
            }
        }

        return [$form, $masked];
    }

    /**
     * @param array<array-key, mixed> $element
     */
    public static function isSecret(array $element): bool
    {
        $rawType = $element['type'] ?? '';
        $type = \is_string($rawType) ? strtolower($rawType) : '';
        if ($type === 'password') {
            return true;
        }
        if (\in_array($type, self::NEVER_SECRET_TYPES, true)) {
            return false;
        }

        $rawName = $element['name'] ?? '';
        $name = \is_string($rawName) ? RouteName::normalize($rawName) : '';
        foreach (self::SECRET_WORDS as $word) {
            if (strpos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }
}
