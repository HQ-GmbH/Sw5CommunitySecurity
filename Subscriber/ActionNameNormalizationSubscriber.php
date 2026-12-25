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
use Enlight_Controller_Action;
use Enlight_Controller_ActionEventArgs;
use ReflectionMethod;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FieldGuard\RouteName;

/**
 * Module "Spelling hardening", route names: gives the request the name of the
 * action method that is about to run.
 *
 * The dispatcher resolves names loosely
 * (Enlight_Controller_Dispatcher_Default::getActionMethod(),
 * Components/DispatchFormatHelper), while the backend permission check
 * (Plugins/Default/Backend/Auth/Bootstrap.php, checkAuth()), the CSRF GET
 * protection (Components/CSRFTokenValidator::isProtected()) and event
 * subscribers compare the raw name from the URL. With the method's own name in
 * the request, all of them judge the action that really runs.
 *
 * Runs first at Enlight_Controller_Action_PreDispatch: the controller object
 * and method are already chosen then, so the dispatched action never changes.
 */
final class ActionNameNormalizationSubscriber implements SubscriberInterface
{
    private const MODULES = ['frontend', 'widgets', 'backend'];

    /**
     * Listeners run in ascending order; the core listeners start at 0.
     */
    private const BEFORE_CORE = -1000;

    private const METHOD_SUFFIX = 'Action';

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    public function __construct(DefaultShopConfigSource $config)
    {
        $this->config = $config;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch' => ['onPreDispatch', self::BEFORE_CORE],
        ];
    }

    public function onPreDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        if (!\in_array(strtolower((string) $request->getModuleName()), self::MODULES, true)
            || !$this->config->getForDefaultShop()->spellingGuardEnabled) {
            return;
        }

        $controller = $args->getSubject();
        $dispatcher = $controller->Front()->Dispatcher();

        $controllerName = (string) $request->getControllerName();
        if (RouteName::hasIgnoredCharacters($controllerName)) {
            $formatted = $dispatcher->formatControllerName($controllerName);
            if (\is_string($formatted)) {
                $request->setControllerName($formatted);
            }
        }

        $action = $this->methodName($controller, (string) $dispatcher->getActionMethod($request));
        if ($action !== null && $action !== $request->getActionName()) {
            $request->setActionName($action);
        }
    }

    /**
     * The action name as declared in the controller, or null if the controller
     * has no such method (the core then answers "not found").
     */
    private function methodName(Enlight_Controller_Action $controller, string $method): ?string
    {
        if (!method_exists($controller, $method)) {
            return null;
        }

        $declared = (new ReflectionMethod($controller, $method))->getName();
        $length = \strlen($declared) - \strlen(self::METHOD_SUFFIX);

        return $length > 0 ? substr($declared, 0, $length) : null;
    }
}
