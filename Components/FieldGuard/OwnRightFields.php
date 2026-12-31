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
 * Lists of the backend that have a right of their own, but could also be sent
 * together with the record they belong to. Shopware's modules do not send them.
 */
final class OwnRightFields
{
    /**
     * Controller => action => [field, ACL resource, privilege].
     */
    private const FIELDS = [
        'voucher' => ['savevoucher' => ['codes', 'voucher', 'generate']],
        'blog' => ['saveblogarticle' => ['comments', 'blog', 'comments']],
        'article' => ['save' => ['votes', 'vote', 'accept']],
    ];

    /**
     * @return array{0: string, 1: string, 2: string}|null field, ACL resource, privilege
     */
    public static function forRequest(string $controller, string $action): ?array
    {
        return self::FIELDS[RouteName::normalize($controller)][RouteName::normalize($action)] ?? null;
    }

    /**
     * Setters are found without regard to upper and lower case.
     *
     * @param array<array-key, mixed> $params
     *
     * @return list<string>
     */
    public static function keys(array $params, string $field): array
    {
        $keys = [];
        foreach (array_keys($params) as $key) {
            if (\is_string($key) && strcasecmp($key, $field) === 0) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
