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

namespace Sw5CommunitySecurity\Subscriber;

use Enlight\Event\SubscriberInterface;
use Enlight_Controller_ActionEventArgs;
use Enlight_Controller_Request_RequestHttp;
use Psr\Log\LoggerInterface;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FieldGuard\CanonicalFieldGuard;
use Sw5CommunitySecurity\Components\FieldGuard\ProtectedBackendFields;

/**
 * Module "Spelling hardening", fields: removes request fields that would reach
 * a protected model property under a different case of its name
 * (see CanonicalFieldGuard, ProtectedBackendFields).
 *
 * Runs last at Enlight_Controller_Action_PreDispatch, when JSON bodies have
 * been decoded into the POST data: for the REST API by
 * Plugins/Default/Core/RestApi (Enlight_Controller_Front_PreDispatch), for the
 * backend by Enlight's JsonRequest plugin (same event as here). The correctly
 * spelled field stays in the request and is checked by the core as before.
 */
final class BackendFieldGuardSubscriber implements SubscriberInterface
{
    /**
     * Listeners run in ascending order; the core listeners start at 0.
     */
    private const AFTER_CORE = 1000;

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(DefaultShopConfigSource $config, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch' => ['onPreDispatch', self::AFTER_CORE],
        ];
    }

    public function onPreDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        if (!$request instanceof Enlight_Controller_Request_RequestHttp) {
            return;
        }

        $module = strtolower((string) $request->getModuleName());
        $protected = ProtectedBackendFields::forRequest($module, (string) $request->getControllerName(), (string) $request->getActionName());
        if ($protected === [] || !$this->config->getForDefaultShop()->spellingGuardEnabled) {
            return;
        }

        $guard = new CanonicalFieldGuard($protected);

        [, $inQuery] = $guard->clean($request->query->all());
        foreach ($inQuery as $key) {
            $request->setQuery($key, null);
        }

        [$post, $inPost] = $guard->clean($request->request->all(), $module === 'api');
        if ($inPost !== []) {
            $request->replacePost($post);
        }

        [, $inParams] = $guard->clean($request->getUserParams());
        foreach ($inParams as $key) {
            $request->setParam($key, null);
        }

        $removed = array_values(array_unique(array_merge($inQuery, $inPost, $inParams)));
        if ($removed === []) {
            return;
        }

        // Only route and field names, never values, user names or addresses.
        $this->logger->warning('Spelling hardening removed request fields that disguise a protected field.', [
            'route' => self::routePart($module) . '/' . self::routePart((string) $request->getControllerName()) . '/' . self::routePart((string) $request->getActionName()),
            'fields' => array_map([self::class, 'routePart'], $removed),
        ]);
    }

    /**
     * Only a plain name is logged; anything else could be attacker-controlled.
     */
    private static function routePart(string $name): string
    {
        return preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1 ? $name : '[other]';
    }
}
