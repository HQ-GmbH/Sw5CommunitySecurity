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

namespace Sw5CommunitySecurity\Components\PageCache;

/**
 * Decides whether a page or block shows data of a single visitor or individual
 * prices and so must not be stored in Shopware's page cache for others.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class PersonalResponse
{
    public const CONTEXT_COOKIE = 'x-cache-context-hash';

    /**
     * View variables of Shopware 5.7.20 that only hold data of the current visitor.
     */
    private const PERSONAL_VARIABLES = [
        'userInfo',
        'sBasketQuantity',
        'sNotesQuantity',
        'sComparisons',
        'NotificationVariants',
        'WaitingForOptInApprovement',
        'NotifyAlreadyRegistered',
    ];

    /**
     * @param array<array-key, mixed> $variables the view's template variables
     */
    public static function showsPersonalData(array $variables): bool
    {
        foreach (self::PERSONAL_VARIABLES as $name) {
            if (self::isFilled($variables[$name] ?? null)) {
                return true;
            }
        }

        // prefilled forms
        return \is_array($variables['sFormData'] ?? null) && self::containsValue($variables['sFormData']);
    }

    /**
     * True if the answer sets another context cookie than the request sent.
     *
     * @param iterable<array-key, mixed> $responseCookies as Enlight_Controller_Response_ResponseHttp::getCookies() returns them
     */
    public static function hasOutdatedContext(?string $requestCookie, iterable $responseCookies): bool
    {
        foreach ($responseCookies as $cookie) {
            if (\is_array($cookie) && ($cookie['name'] ?? null) === self::CONTEXT_COOKIE) {
                $value = $cookie['value'] ?? '';

                return (\is_scalar($value) ? (string) $value : '') !== (string) $requestCookie;
            }
        }

        return false;
    }

    /**
     * True if the tax rules of the current guest differ from those of a guest without a chosen country.
     */
    public static function hasOwnTaxRules(string $currentTaxRules, string $defaultTaxRules): bool
    {
        return $currentTaxRules !== $defaultTaxRules;
    }

    /**
     * Like empty(), which the coding rules of this plugin do not allow.
     *
     * @param mixed $value
     */
    public static function isFilled($value): bool
    {
        return !\in_array($value, [null, false, 0, 0.0, '', '0', []], true);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function containsValue(array $values): bool
    {
        foreach ($values as $value) {
            if (\is_array($value) ? self::containsValue($value) : (\is_scalar($value) && trim((string) $value) !== '')) {
                return true;
            }
        }

        return false;
    }
}
