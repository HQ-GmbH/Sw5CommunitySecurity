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

use Psr\Container\ContainerInterface;
use Shopware_Components_Acl;
use Shopware_Components_Auth;
use Zend_Acl_Role_Interface;

/**
 * Rights of the backend user of the current request, judged like the core
 * (Plugins/Default/Backend/Auth/Bootstrap.php). Without a login, role or ACL
 * resource nothing is restricted here; the core refuses such requests itself.
 * The first answer is kept for the request: once an action registers a shop,
 * the login of the backend can no longer be read.
 */
final class BackendRights
{
    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @var array<string, bool>
     */
    private array $answers = [];

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    public function has(string $resource, string $privilege): bool
    {
        return $this->answers[$resource . '/' . $privilege] ??= $this->ask($resource, $privilege);
    }

    /**
     * @param list<array{0: string, 1: string}> $rights ACL resource and privilege
     */
    public function hasOneOf(array $rights): bool
    {
        foreach ($rights as [$resource, $privilege]) {
            if ($this->has($resource, $privilege)) {
                return true;
            }
        }

        return $rights === [];
    }

    private function ask(string $resource, string $privilege): bool
    {
        $auth = $this->container->get('auth');
        $acl = $this->container->get('acl');
        if (!$auth instanceof Shopware_Components_Auth || !$acl instanceof Shopware_Components_Acl || !$auth->hasIdentity()) {
            return true;
        }

        $identity = $auth->getIdentity();
        $role = \is_object($identity) && isset($identity->role) ? $identity->role : null;
        if ((!\is_string($role) && !$role instanceof Zend_Acl_Role_Interface) || !$acl->has($resource)) {
            return true;
        }

        return (bool) $acl->isAllowed($role, $resource, $privilege);
    }
}
