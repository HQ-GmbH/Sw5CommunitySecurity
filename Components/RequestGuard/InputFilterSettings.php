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

namespace Sw5CommunitySecurity\Components\RequestGuard;

use Enlight_Plugin_PluginManager;
use Shopware_Components_Plugin_Bootstrap;
use Shopware_Components_Plugin_Namespace;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

/**
 * Reads how Shopware's input filter
 * (engine/Shopware/Plugins/Default/Frontend/InputFilter) handles HTML tags.
 */
final class InputFilterSettings
{
    /**
     * Password fields the input filter keeps unchanged. Shopware 5.7 has them
     * in the public property stripTagsWhiteList, 5.6 only inside the method.
     */
    private const EXEMPT_FIELDS = [
        'frontend/account/login' => ['password'],
        'frontend/account/savepassword' => ['password', 'passwordConfirmation', 'currentPassword'],
        'frontend/register/ajax_validate_email' => ['password'],
        'frontend/register/ajax_validate_password' => ['password'],
        'frontend/register/saveregister' => ['password'],
        'frontend/account/resetpassword' => ['password', 'passwordConfirmation'],
        'frontend/account/saveemail' => ['currentPassword'],
    ];

    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    /**
     * @param string $route module/controller/action in lower case, as in the input filter
     *
     * @return list<string>|null fields that keep their tags; null if the shop does not remove tags at all
     */
    public function fieldsKeepingTags(string $route): ?array
    {
        try {
            $plugins = $this->container->get('plugins');
            $namespace = $plugins instanceof Enlight_Plugin_PluginManager ? $plugins->get('Frontend') : null;
            $filter = $namespace instanceof Shopware_Components_Plugin_Namespace ? $namespace->get('InputFilter') : null;
            if (!$filter instanceof Shopware_Components_Plugin_Bootstrap
                || !(bool) $filter->Config()->get('strip_tags')
                || !$filter->Plugin()->getActive()) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }

        $fields = self::EXEMPT_FIELDS[$route] ?? [];
        // Other plugins may have added fields of their own.
        $added = get_object_vars($filter)['stripTagsWhiteList'] ?? null;
        if (\is_array($added) && \is_array($added[$route] ?? null)) {
            foreach ($added[$route] as $field) {
                if (\is_string($field)) {
                    $fields[] = $field;
                }
            }
        }

        return array_values(array_unique($fields));
    }
}
