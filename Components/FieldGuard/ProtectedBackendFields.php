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
 * The model properties that backend and REST-API actions guard by their exact
 * name before ModelEntity::fromArray() fills them, and that a different case of
 * the same name would reach unguarded (see CanonicalFieldGuard).
 *
 * Keyed by module and controller in lower case, then by action in lower case;
 * the action list "*" applies to every action of that controller. The values
 * are the canonical property names.
 *
 * Shopware 5.7.20:
 * - ProductFeed::saveFeedAction() removes 'ownFilter' without the right 'sqli'
 *   and applies basename() to 'fileName'; 'hash' and 'fileName' build the
 *   export file path (getHash() . '_' . getFileName()).
 * - Shipping::saveDispatch() (create/update) removes 'bindSql' and
 *   'calculationSql' without the right 'sql_rule'.
 * - Partner::savePartnerAction() unset()s 'date' so the creation date is kept.
 * - The REST user resource (Api/Resource/User) hashes 'password' and sets
 *   'encoder'; 'sessionId' and 'apiKey' are server-managed. A second spelling
 *   would overwrite the hash with the raw value or set a chosen session.
 */
final class ProtectedBackendFields
{
    private const BACKEND = [
        'productfeed' => [
            'savefeed' => ['ownFilter', 'fileName', 'hash'],
        ],
        'shipping' => [
            'createdispatch' => ['bindSql', 'calculationSql'],
            'updatedispatch' => ['bindSql', 'calculationSql'],
        ],
        'partner' => [
            'savepartner' => ['date'],
        ],
    ];

    private const API = [
        'users' => [
            '*' => ['password', 'encoder', 'sessionId', 'apiKey'],
        ],
    ];

    /**
     * @return list<string> canonical property names protected for this request, or [] if none
     */
    public static function forRequest(string $module, string $controller, string $action): array
    {
        switch (strtolower($module)) {
            case 'backend':
                $map = self::BACKEND;
                break;
            case 'api':
                $map = self::API;
                break;
            default:
                return [];
        }

        $controllerFields = $map[RouteName::normalize($controller)] ?? null;
        if ($controllerFields === null) {
            return [];
        }

        $fields = $controllerFields['*'] ?? [];
        $action = RouteName::normalize($action);
        if (isset($controllerFields[$action])) {
            $fields = array_merge($fields, $controllerFields[$action]);
        }

        return array_values(array_unique($fields));
    }
}
