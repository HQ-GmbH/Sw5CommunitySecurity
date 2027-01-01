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
 * Rights for models that the generic searches of the backend can return.
 * Only models with confidential data are listed. Master data for selection
 * fields (products, categories, countries, shops, ...) and models of plugins
 * stay available to every role.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class EntityRights
{
    private const CORE = 'shopware\models\\';

    private const CUSTOMER = [['customer', 'read'], ['customer', 'detail'], ['order', 'read']];

    private const ORDER = [['order', 'read'], ['canceledorder', 'read']];

    /**
     * Master data inside of the namespaces below.
     */
    private const OPEN = [
        'customer\group', 'customer\pricegroup', 'customer\discount', 'order\status', 'order\detailstatus',
        'attribute\customergroup', 'attribute\customerstream',
    ];

    /**
     * Beginning of the model name without Shopware\Models => rights, one of them is enough.
     */
    private const RIGHTS = [
        'customer\\' => self::CUSTOMER,
        'attribute\customer' => self::CUSTOMER,
        'customerstream\mapping' => self::CUSTOMER,
        'payment\paymentinstance' => self::CUSTOMER,
        'order\\' => self::ORDER,
        'attribute\order' => self::ORDER,
        'user\\' => [['usermanager', 'read']],
        'attribute\user' => [['usermanager', 'read']],
        'config\\' => [['config', 'read']],
        'commentconfirm\\' => [['config', 'read']],
        'mail\\' => [['mail', 'read']],
        'log\\' => [['log', 'read']],
        'newsletter\\' => [['newslettermanager', 'read']],
        'partner\\' => [['partner', 'read']],
        'voucher\\' => [['voucher', 'read']],
        'productfeed\\' => [['productfeed', 'read']],
        'plugin\license' => [['pluginmanager', 'read']],
        'article\esd' => [['article', 'read']],
        'article\notification' => [['notification', 'read']],
        'article\vote' => [['vote', 'read']],
        'blog\comment' => [['blog', 'read']],
    ];

    /**
     * @return list<array{0: string, 1: string}> ACL resource and privilege; empty if no right is needed
     */
    public static function forEntity(string $entity): array
    {
        $name = strtolower(ltrim($entity, '\\'));
        if (strpos($name, self::CORE) !== 0) {
            return [];
        }

        $name = (string) substr($name, \strlen(self::CORE));
        if (\in_array($name, self::OPEN, true)) {
            return [];
        }
        foreach (self::RIGHTS as $beginning => $rights) {
            if (strpos($name, $beginning) === 0) {
                return $rights;
            }
        }

        return [];
    }

    /**
     * Entries for already selected records that the role must not see. They
     * repeat only the requested ids: with an empty answer the selection fields
     * would lose the stored value when the form is saved.
     *
     * @param mixed $ids list of ids or its JSON notation
     *
     * @return list<array{id: int, label: string, name: string, number: string, articleNumber: string, company: string}>
     */
    public static function placeholders($ids): array
    {
        $ids = \is_string($ids) ? json_decode($ids, true) : $ids;
        $entries = [];
        foreach (\is_array($ids) ? $ids : [$ids] as $id) {
            if ((!\is_int($id) && !\is_string($id)) || preg_match('/^[1-9][0-9]{0,9}\z/', (string) $id) !== 1) {
                continue;
            }
            // Fields that the selection fields of the backend use as label;
            // the template for customers needs "company".
            $label = '#' . $id;
            $entries[(int) $id] = ['id' => (int) $id, 'label' => $label, 'name' => $label, 'number' => $label, 'articleNumber' => $label, 'company' => ''];
        }

        return array_values($entries);
    }
}
