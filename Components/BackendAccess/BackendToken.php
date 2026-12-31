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

use Enlight_Controller_Request_Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Same check as Shopware\Components\CSRFTokenValidator, for actions that it leaves out.
 */
final class BackendToken
{
    private const HEADER = 'X-CSRF-Token';
    private const PARAMETER = '__csrf_token';

    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    public function isValid(Enlight_Controller_Request_Request $request): bool
    {
        if ($this->container->hasParameter('shopware.csrfprotection.backend') && !(bool) $this->container->getParameter('shopware.csrfprotection.backend')) {
            return true;
        }

        $session = $this->container->get('backendsession');
        $expected = \is_object($session) && method_exists($session, 'offsetGet') ? $session->offsetGet(self::HEADER) : null;
        $token = $request->getHeader(self::HEADER);
        if (!\is_string($token) || $token === '') {
            $token = $request->getParam(self::PARAMETER);
        }

        return \is_string($expected) && $expected !== '' && \is_string($token) && hash_equals($expected, $token);
    }
}
