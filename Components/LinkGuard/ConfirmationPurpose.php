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

namespace Sw5CommunitySecurity\Components\LinkGuard;

use Sw5CommunitySecurity\Components\FieldGuard\RouteName;

/**
 * Purpose of confirmation codes sent by mail (s_core_optin.type).
 *
 * All codes are stored in one table; the actions listed here only accept
 * codes of their own type.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ConfirmationPurpose
{
    /**
     * Replaces a code of another purpose; no stored code has this value.
     */
    public const INVALID_CODE = 'sw5cs-invalid';

    /**
     * Controller => [request parameter, stored type]. Blog comments are
     * stored without a type.
     */
    private const PURPOSES = [
        'detail' => [
            ['sConfirmation', 'swProductVote'],
            ['sNotificationConfirmation', 'swNotification'],
        ],
        'newsletter' => [['sConfirmation', 'swNewsletter']],
        'blog' => [['sConfirmation', '']],
    ];

    /**
     * @return list<array{string, string}> [request parameter, expected type]
     */
    public static function forController(string $controller): array
    {
        return self::PURPOSES[RouteName::normalize($controller)] ?? [];
    }
}
