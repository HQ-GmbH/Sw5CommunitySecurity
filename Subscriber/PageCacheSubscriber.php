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
use Enlight_Controller_EventArgs;
use Enlight_Controller_Request_RequestHttp;
use Enlight_Controller_Response_ResponseHttp;
use Enlight_Event_EventArgs;
use Shopware\Bundle\StoreFrontBundle\Service\ContextServiceInterface;
use Shopware\Bundle\StoreFrontBundle\Struct\ShopContextInterface;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\PageCache\ParameterCookies;
use Sw5CommunitySecurity\Components\PageCache\PersonalResponse;
use Sw5CommunitySecurity\Components\Secret\InstallationSecret;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

/**
 * Module "Page cache" (plugin setting "pageCacheGuardEnabled", default on):
 * keeps Shopware's page cache (HTTP cache) from storing pages and blocks with
 * data of a single visitor or individual prices for others.
 *
 * - Enlight_Controller_Front_RouteShutdown: cleans the storefront request (ParameterCookies).
 * - Enlight_Controller_Action_PostDispatch at position 1000, after the HttpCache
 *   plugin (399) and the ViewRenderer (400): a public answer that PersonalResponse
 *   finds personal is sent with "private, no-cache" instead.
 *
 * - Shopware_Plugins_HttpCache_ContextCookieValue: adds the secret of the installation
 *   to the value of the customer group cookie.
 *
 * Without the HttpCache plugin no answer is public, so nothing changes.
 */
final class PageCacheSubscriber implements SubscriberInterface
{
    private const POST_DISPATCH_POSITION = 1000;

    private const STOREFRONT_MODULES = ['frontend', 'widgets'];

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
    private InstallationSecret $secret;

    public function __construct(DefaultShopConfigSource $config, ContainerInterface $container, InstallationSecret $secret)
    {
        $this->config = $config;
        $this->container = $container;
        $this->secret = $secret;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Front_RouteShutdown' => 'onRouteShutdown',
            'Enlight_Controller_Action_PostDispatch' => ['onPostDispatch', self::POST_DISPATCH_POSITION],
            'Shopware_Plugins_HttpCache_ContextCookieValue' => 'onContextCookieValue',
        ];
    }

    public function onRouteShutdown(Enlight_Controller_EventArgs $args): void
    {
        $request = $args->getRequest();
        if (!$request instanceof Enlight_Controller_Request_RequestHttp
            || !\in_array(strtolower((string) $request->getModuleName()), self::STOREFRONT_MODULES, true)
            || !$this->config->getForDefaultShop()->pageCacheGuardEnabled) {
            return;
        }

        // Only the cookie bag of the request; $_COOKIE stays unchanged
        foreach (ParameterCookies::toRemove(array_keys($request->cookies->all())) as $name) {
            $request->cookies->remove($name);
        }

        $request->query->remove(ParameterCookies::INTERNAL_PARAMETER);
        $request->request->remove(ParameterCookies::INTERNAL_PARAMETER);
        $request->setParam(ParameterCookies::INTERNAL_PARAMETER, null);
    }

    /**
     * The core hashes this value for the cookie that selects the cached pages
     * of a customer group.
     *
     * @return mixed
     */
    public function onContextCookieValue(Enlight_Event_EventArgs $args)
    {
        $value = $args->getReturn();

        return \is_string($value) && $this->config->getForDefaultShop()->pageCacheGuardEnabled
            ? $value . '|' . $this->secret->get('page-cache-context')
            : $value;
    }

    public function onPostDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $response = $args->getResponse();
        $controller = $args->getSubject();
        if (!$request instanceof Enlight_Controller_Request_RequestHttp
            || !$response instanceof Enlight_Controller_Response_ResponseHttp
            || !$controller instanceof Enlight_Controller_Action
            || !$request->isDispatched()
            || $response->isException()
            || !$response->headers->hasCacheControlDirective('public')
            || !\in_array(strtolower((string) $request->getModuleName()), self::STOREFRONT_MODULES, true)
            || !$this->config->getForDefaultShop()->pageCacheGuardEnabled) {
            return;
        }

        $view = $controller->View();
        $variables = $view !== null && $view->hasTemplate() ? $view->getAssign() : [];

        if (!PersonalResponse::showsPersonalData(\is_array($variables) ? $variables : [])
            && !PersonalResponse::hasOutdatedContext($this->requestCookie($request), $response->getCookies())
            && !$this->guestHasOwnTaxRules()) {
            return;
        }

        $response->headers->set('cache-control', 'private, no-cache', true);
        $response->headers->remove('x-shopware-allow-nocache');
        $response->headers->remove('x-shopware-cache-id');
    }

    private function requestCookie(Enlight_Controller_Request_RequestHttp $request): ?string
    {
        $value = $request->cookies->get(PersonalResponse::CONTEXT_COOKIE);

        return \is_string($value) ? $value : null;
    }

    /**
     * Shopware puts the first country into the session of every guest who
     * opens the basket (Checkout::getSelectedCountry()), so the country alone
     * says nothing; only other tax rules than those of a guest without one do.
     */
    private function guestHasOwnTaxRules(): bool
    {
        if (!$this->container->initialized('session')) {
            return false;
        }

        $session = $this->container->get('session');
        if (!\is_object($session) || !method_exists($session, 'offsetGet')
            || PersonalResponse::isFilled($session->offsetGet('sUserGroup'))
            || (!PersonalResponse::isFilled($session->offsetGet('sCountry'))
                && !PersonalResponse::isFilled($session->offsetGet('sArea'))
                && !PersonalResponse::isFilled($session->offsetGet('sState')))) {
            return false;
        }

        try {
            $contextService = $this->container->get(ContextServiceInterface::class);
            if (!$contextService instanceof ContextServiceInterface) {
                return false;
            }

            $current = $contextService->getShopContext();
            $default = $contextService->createShopContext(
                $current->getShop()->getId(),
                $current->getCurrency()->getId(),
                $current->getCurrentCustomerGroup()->getKey(),
            );

            return PersonalResponse::hasOwnTaxRules($this->taxRules($current), $this->taxRules($default));
        } catch (Throwable $e) {
            // If the comparison fails, the page is not stored: the safe side
            return true;
        }
    }

    private function taxRules(ShopContextInterface $context): string
    {
        return (string) json_encode($context->getTaxRules());
    }
}
