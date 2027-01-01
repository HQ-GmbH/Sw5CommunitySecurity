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
use Enlight_Controller_Exception;
use Enlight_Controller_Request_Request;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Shopware_Components_Acl;
use Shopware_Components_Auth;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FieldGuard\RouteName;
use Sw5CommunitySecurity\Components\FieldGuard\SecretConfigMasker;
use Zend_Acl_Role_Interface;

/**
 * Module "Spelling hardening", configuration settings: keeps stored secret
 * values out of reach of backend roles that may read but not change the
 * configuration.
 *
 * Shopware's Config controller returns the saved values of every setting to a
 * role with the right 'config' read, and lets the request filter and sort them
 * (Config::getFormAction()/getListAction()/getValuesAction(),
 * engine/Shopware/Controllers/Backend/Config.php). The generic entity search
 * (Search::searchAction()) runs a term search over any model without a per
 * entity right. Together these let such a role read or guess SMTP and API
 * passwords.
 *
 * This subscriber, for roles without the right 'config' update:
 *  - removes filter and sort entries that target a value column on the Config
 *    read actions (blocks guessing a secret value one character at a time);
 *  - blanks secret values in the getForm result (SecretConfigMasker);
 *  - blocks the generic entity search for the Config value and element models.
 *
 * Roles with 'config' update (editors, administrators) are not affected, so the
 * normal settings editing is unchanged.
 */
final class BackendConfigExposureSubscriber implements SubscriberInterface
{
    private const VALUE_ACTIONS = ['getform', 'getlist', 'gettablelist', 'getvalues'];

    /**
     * Configuration models with a value column.
     */
    private const BLOCKED_ENTITIES = '/config\\\\(?:value|element)/i';

    private const CLASS_NAME = '/^[A-Za-z0-9_\\\\]*$/D';

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @readonly
     */
    private SecretConfigMasker $masker;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(DefaultShopConfigSource $config, ContainerInterface $container, SecretConfigMasker $masker, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->container = $container;
        $this->masker = $masker;
        $this->logger = $logger;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Backend_Config' => 'onConfigPreDispatch',
            'Enlight_Controller_Action_PostDispatch_Backend_Config' => 'onConfigPostDispatch',
            'Enlight_Controller_Action_PreDispatch_Backend_Search' => 'onSearchPreDispatch',
            'Enlight_Controller_Action_PreDispatch_Backend_EntitySearch' => 'onSearchPreDispatch',
        ];
    }

    public function onConfigPreDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        if (!$this->enabled() || $this->mayChangeConfig()) {
            return;
        }

        $request = $args->getRequest();
        $action = RouteName::normalize((string) $request->getActionName());
        if (!\in_array($action, self::VALUE_ACTIONS, true)) {
            return;
        }

        $this->stripValueFilter($request, 'filter');
        $this->stripValueFilter($request, 'sort');
    }

    public function onConfigPostDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        if (!$this->enabled() || $this->mayChangeConfig()) {
            return;
        }

        $request = $args->getRequest();
        if (RouteName::normalize((string) $request->getActionName()) !== 'getform') {
            return;
        }

        $view = $args->getSubject()->View();
        if ($view === null) {
            return;
        }

        $data = $view->getAssign('data');
        if (!\is_array($data)) {
            return;
        }

        [$masked, $names] = $this->masker->mask($data);
        if ($names === []) {
            return;
        }

        $view->assign('data', $masked);
        $this->logger->info('Spelling hardening masked secret settings for a role without config update.', [
            'count' => \count($names),
        ]);
    }

    public function onSearchPreDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        if (!$this->enabled() || $this->mayChangeConfig()) {
            return;
        }

        $request = $args->getRequest();
        if (RouteName::normalize((string) $request->getActionName()) !== 'search') {
            return;
        }

        // The name ends up in a DQL FROM clause; anything but a class name could
        // hide a second model behind an allowed one.
        $entity = $request->getParam(RouteName::normalize((string) $request->getControllerName()) === 'entitysearch' ? 'model' : 'entity');
        if (!\is_string($entity)
            || (preg_match(self::CLASS_NAME, $entity) === 1 && preg_match(self::BLOCKED_ENTITIES, $entity) !== 1)) {
            return;
        }

        $this->logger->warning('Spelling hardening blocked an entity search for a configuration model.');

        // Stop before the action queries the model and returns its value column.
        // Mirrors how the core refuses a forbidden backend action.
        throw new Enlight_Controller_Exception('Insufficient Permissions', 403);
    }

    private function enabled(): bool
    {
        return $this->config->getForDefaultShop()->spellingGuardEnabled;
    }

    /**
     * Removes filter or sort entries whose property targets a value column; the
     * remaining entries are kept, so legitimate filtering by name still works.
     */
    private function stripValueFilter(Enlight_Controller_Request_Request $request, string $param): void
    {
        $entries = $request->getParam($param);
        if (!\is_array($entries)) {
            return;
        }

        // Both forms QueryBuilder::addFilter() accepts: rows with "property"
        // and the short form property => value.
        $kept = [];
        $removed = false;
        foreach ($entries as $key => $entry) {
            $property = \is_array($entry) && isset($entry['property']) ? $entry['property'] : $key;
            if (\is_string($property) && stripos($property, 'value') !== false) {
                $removed = true;
                continue;
            }
            $kept[$key] = $entry;
        }

        if ($removed) {
            $request->setParam($param, $kept);
            $this->logger->warning('Spelling hardening removed a configuration ' . $param . ' on a value column.');
        }
    }

    /**
     * Same check as the core (Plugins/Default/Backend/Auth/Bootstrap.php,
     * checkAuth()/isAllowed()). Without a login the core refuses the request.
     */
    private function mayChangeConfig(): bool
    {
        $auth = $this->container->get('auth');
        $acl = $this->container->get('acl');
        // Without auth or acl the context cannot be judged; the core refuses
        // the request in that case anyway.
        if (!$auth instanceof Shopware_Components_Auth || !$acl instanceof Shopware_Components_Acl || !$auth->hasIdentity()) {
            return true;
        }

        $identity = $auth->getIdentity();
        $role = \is_object($identity) && isset($identity->role) ? $identity->role : null;
        if ((!\is_string($role) && !$role instanceof Zend_Acl_Role_Interface) || !$acl->has('config')) {
            return true;
        }

        return (bool) $acl->isAllowed($role, 'config', 'update');
    }
}
