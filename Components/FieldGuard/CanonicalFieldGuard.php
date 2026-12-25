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
 * Finds request fields that reach a protected model property under a different
 * spelling of its name.
 *
 * Shopware fills models with ModelEntity::fromArray()
 * (engine/Shopware/Components/Model/ModelEntity.php): for every key it builds
 * 'set' . ucfirst($key) and calls it when method_exists() is true. PHP matches
 * method names without regard to case, so OwnFilter, OWNFILTER and ownfilter
 * all reach setOwnFilter(). Backend actions guard such a property by its exact
 * name (ProductFeed removes 'ownFilter' without the right 'sqli',
 * Shipping removes 'bindSql'/'calculationSql' without 'sql_rule',
 * the REST user resource hashes 'password' and overwrites 'encoder'), so a key
 * in another case slips past the guard and still reaches the setter.
 *
 * Underscores, hyphens and dots do NOT help an attacker here: 'own_filter'
 * becomes setOwn_filter(), which does not exist, so the value never reaches the
 * property. Only the case differs, therefore the match is by lower case and the
 * exactly-spelled key is always left in place: the core checks it itself.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class CanonicalFieldGuard
{
    /**
     * Protected property names in their exact (canonical) spelling.
     *
     * @var array<string, string> lower case => canonical
     */
    private array $canonical = [];

    /**
     * @param list<string> $protectedFields canonical property names, e.g. ['ownFilter', 'fileName']
     */
    public function __construct(array $protectedFields)
    {
        foreach ($protectedFields as $field) {
            $this->canonical[strtolower($field)] = $field;
        }
    }

    /**
     * Returns the keys in $params that reach a protected property under a
     * spelling other than its canonical one. The canonical key itself is never
     * returned, even when a disguised twin is present.
     *
     * @param array<array-key, mixed> $params
     *
     * @return list<string> the keys to remove, in input order
     */
    public function disguisedKeys(array $params): array
    {
        $disguised = [];
        foreach (array_keys($params) as $key) {
            if (!\is_string($key)) {
                continue;
            }
            $lower = strtolower($key);
            if (isset($this->canonical[$lower]) && $key !== $this->canonical[$lower]) {
                $disguised[] = $key;
            }
        }

        return $disguised;
    }

    /**
     * Removes the disguised keys; with $rows also from each row of a list, as
     * the REST API accepts it for batch requests.
     *
     * @param array<array-key, mixed> $params
     *
     * @return array{0: array<array-key, mixed>, 1: list<string>} cleaned params and removed keys
     */
    public function clean(array $params, bool $rows = false): array
    {
        $removed = $this->disguisedKeys($params);
        foreach ($removed as $key) {
            unset($params[$key]);
        }

        if ($rows) {
            foreach ($params as $index => $row) {
                if (!\is_int($index) || !\is_array($row)) {
                    continue;
                }
                [$params[$index], $found] = $this->clean($row);
                $removed = array_merge($removed, $found);
            }
        }

        return [$params, array_values(array_unique($removed))];
    }
}
