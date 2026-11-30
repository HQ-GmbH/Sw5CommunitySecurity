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
use Enlight_Controller_EventArgs;
use Enlight_Controller_Request_RequestHttp;
use Enlight_Controller_Response_ResponseHttp;
use Psr\Log\LoggerInterface;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\RequestGuard\PostOnlyActions;

/**
 * Module "Request hardening": notepad and product comparison only with POST
 * or Ajax (plugin setting "storefrontPostOnlyEnabled", default off; see PostOnlyActions).
 *
 * Ajax requests (header "X-Requested-With: XMLHttpRequest") stay allowed: the
 * Responsive theme removes items from the comparison menu with $.ajax() and
 * no "method", i.e. GET (themes/Frontend/Responsive/frontend/_public/src/js/jquery.product-compare-menu.js,
 * onDeleteCompare/onDeleteItem). A page on another site cannot set this header
 * without a CORS preflight, which Shopware does not answer, so links and images
 * of other sites, the case this option is about, are still rejected.
 *
 * Runs at Enlight_Controller_Front_PreDispatch (engine/Library/Enlight/Controller/Front.php,
 * dispatch()). A request with another method is not dispatched to the changing
 * action but routed to the "index" action of the same controller, which only
 * shows the list, and answered with status 405 and "Allow: POST". Resetting
 * "dispatched" instead would repeat PreDispatch in an endless loop.
 */
final class StorefrontMethodSubscriber implements SubscriberInterface
{
    private const HTTP_METHOD_NOT_ALLOWED = 405;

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
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Front_PreDispatch' => 'onPreDispatch',
        ];
    }

    public function onPreDispatch(Enlight_Controller_EventArgs $args): void
    {
        $request = $args->getRequest();
        $response = $args->getResponse();
        if (!$request instanceof Enlight_Controller_Request_RequestHttp
            || !$response instanceof Enlight_Controller_Response_ResponseHttp
            || strtolower((string) $request->getModuleName()) !== 'frontend'
            || $request->isPost()
            || $request->isXmlHttpRequest()
            || !PostOnlyActions::requiresPost((string) $request->getControllerName(), (string) $request->getActionName())
            || !$this->config->getForDefaultShop()->storefrontPostOnlyEnabled) {
            return;
        }

        // Only the two known controllers get here, so their names are safe to log.
        $this->logger->warning('Storefront request with an unsuitable method for a changing action was rejected.', [
            'source' => strtolower((string) $request->getControllerName()),
            'method' => \in_array($request->getMethod(), ['GET', 'HEAD', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'], true) ? $request->getMethod() : '[other]',
        ]);

        $request->setActionName('index');
        $response->setStatusCode(self::HTTP_METHOD_NOT_ALLOWED);
        $response->headers->set('Allow', 'POST');
    }
}
