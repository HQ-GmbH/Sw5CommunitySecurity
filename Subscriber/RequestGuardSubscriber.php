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
use Psr\Log\LoggerInterface;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\Config\PluginConfig;
use Sw5CommunitySecurity\Components\RequestGuard\CaptchaInput;
use Sw5CommunitySecurity\Components\RequestGuard\CheckoutReturnValues;
use Sw5CommunitySecurity\Components\RequestGuard\FilterLibrary;
use Sw5CommunitySecurity\Components\RequestGuard\InputFilterSettings;
use Sw5CommunitySecurity\Components\RequestGuard\MarkupStripper;
use Sw5CommunitySecurity\Components\RequestGuard\RequestInspector;

/**
 * Module "Request hardening": clears values with Smarty constructs of known
 * Smarty vulnerabilities and serialized PHP objects from storefront requests
 * (see RequestInspector). Also cleans values after the input filter
 * (MarkupStripper) and checks identifiers in the checkout
 * (CheckoutReturnValues).
 *
 * Runs at Enlight_Controller_Front_RouteShutdown like Shopware's input filter
 * (engine/Shopware/Plugins/Default/Frontend/InputFilter/Bootstrap.php,
 * onRouteShutdown, position -100) and after it, and cleans the same sources:
 * query, post, cookies, $_REQUEST, $_SERVER (request headers, address) and
 * route parameters. Backend and REST API are not touched: there, templates
 * are edited on purpose (template guard).
 */
final class RequestGuardSubscriber implements SubscriberInterface
{
    private const STOREFRONT_MODULES = ['frontend', 'widgets', ''];

    /**
     * Shopware's input filter runs at -100.
     */
    private const BEFORE_INPUT_FILTER = -200;

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private RequestInspector $inspector;

    /**
     * @readonly
     */
    private InputFilterSettings $inputFilter;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(DefaultShopConfigSource $config, RequestInspector $inspector, InputFilterSettings $inputFilter, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->inspector = $inspector;
        $this->inputFilter = $inputFilter;
        $this->logger = $logger;
    }

    /**
     * @return array<string, list<array{0: string, 1: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Front_RouteShutdown' => [
                ['beforeInputFilter', self::BEFORE_INPUT_FILTER],
                ['onRouteShutdown', 0],
            ],
        ];
    }

    public function beforeInputFilter(Enlight_Controller_EventArgs $args): void
    {
        if (!\in_array(strtolower((string) $args->getRequest()->getModuleName()), self::STOREFRONT_MODULES, true)) {
            return;
        }

        $config = $this->config->getForDefaultShop();
        if ($config->requestGuardEnabled && $config->requestGuardFilterLibrary) {
            FilterLibrary::load();
        }
    }

    public function onRouteShutdown(Enlight_Controller_EventArgs $args): void
    {
        $request = $args->getRequest();
        if (!$request instanceof Enlight_Controller_Request_RequestHttp
            || !\in_array(strtolower((string) $request->getModuleName()), self::STOREFRONT_MODULES, true)) {
            return;
        }

        $config = $this->config->getForDefaultShop();
        if (!$config->requestGuardEnabled) {
            return;
        }

        if (CaptchaInput::isIncomplete($request->get(CaptchaInput::START_VALUE), $request->get(CaptchaInput::INPUT))) {
            $request->setParam(CaptchaInput::INPUT, CaptchaInput::WRONG);
        }

        $clean = $this->cleaner($request, $config);
        $removed = [];

        [$query, $found] = $clean($request->query->all(), 'query');
        if ($found !== []) {
            $request->query->replace($query);
            $_GET = $query;
            $removed += $found;
        }

        [$post, $found] = $clean($request->request->all(), 'post');
        if ($found !== []) {
            $request->request->replace($post);
            $_POST = $post;
            $removed += $found;
        }

        [$cookies, $found] = $clean($request->cookies->all(), 'cookie');
        if ($found !== []) {
            $request->cookies->replace($cookies);
            $_COOKIE = $cookies;
            $removed += $found;
        }

        // $_REQUEST mirrors query, post and cookies (request_order) and is what
        // templates read as $smarty.request; Shopware's input filter cleans it
        // too. Not logged separately, its values are already logged above.
        if ($removed !== []) {
            [$requestValues] = $clean($_REQUEST, 'request');
            $_REQUEST = $requestValues;
        }

        // Request headers and the raw address end up in $_SERVER, which
        // templates read as $smarty.server and Enlight's getHeader()/getServer()
        // read from the server bag. Shopware's input filter clears matching
        // values there as well (Plugins/Default/Frontend/InputFilter/Bootstrap.php).
        $server = $request->server->all();
        [$cleanServer, $found] = $clean($server, 'server');
        if ($found !== []) {
            $request->server->replace($cleanServer);
            foreach ($server as $name => $value) {
                $cleanValue = $cleanServer[$name] ?? null;
                if (!\is_string($name) || $value === null || $cleanValue === $value) {
                    continue;
                }
                if (strpos($name, 'HTTP_') === 0) {
                    $header = strtr(strtolower((string) substr($name, 5)), '_', '-');
                } elseif (strpos($name, 'CONTENT_') === 0) {
                    $header = strtr(strtolower($name), '_', '-');
                } else {
                    continue;
                }
                if (\is_string($cleanValue)) {
                    $request->headers->set($header, $cleanValue);
                } else {
                    $request->headers->remove($header);
                }
            }
            $removed += $found;
        }
        [$serverGlobal] = $clean($_SERVER, 'server');
        $_SERVER = $serverGlobal;

        $userParams = $request->getUserParams();
        [$params, $found] = $clean($userParams, 'param');
        if ($found !== []) {
            // setParams() only sets the given keys; removed keys are unset
            // one by one (setParam() with null deletes the entry).
            foreach (array_keys(array_diff_key($userParams, $params)) as $key) {
                $request->setParam((string) $key, null);
            }
            $request->setParams($params);
            $removed += $found;
        }

        if ($removed === []) {
            return;
        }

        // Only route, parameter names and rules: never values, user names or addresses.
        $this->logger->warning('Request hardening removed values from a storefront request.', [
            'source' => self::routePart($request->getModuleName()) . '/' . self::routePart($request->getControllerName()) . '/' . self::routePart($request->getActionName()),
            'rules' => $removed,
        ]);
    }

    /**
     * The checks that are switched on, as one function for all sources.
     *
     * @return callable(array<array-key, mixed>, string): array{0: array<array-key, mixed>, 1: array<string, list<string>>}
     */
    private function cleaner(Enlight_Controller_Request_RequestHttp $request, PluginConfig $config): callable
    {
        $sources = [$request->query->all(), $request->request->all(), $request->cookies->all(), $request->server->all(), $request->getUserParams()];
        $keepTags = null;
        if ($config->requestGuardStripMarkup && MarkupStripper::isNeededFor($sources)) {
            $keepTags = $this->inputFilter->fieldsKeepingTags(strtolower(implode('/', [
                (string) $request->getModuleName(),
                (string) $request->getControllerName(),
                (string) $request->getActionName(),
            ])));
        }
        $checkoutValues = $config->requestGuardCheckoutValues && (bool) $request->getParam(CheckoutReturnValues::MARKER, false);

        return function (array $values, string $prefix) use ($config, $keepTags, $checkoutValues): array {
            // Tags first: removing them must not leave behind what the other checks look for.
            $markup = [];
            if ($keepTags !== null) {
                [$values, $markup] = MarkupStripper::clean($values, $prefix, $keepTags);
            }
            [$values, $removed] = $this->inspector->clean($values, $prefix, $config->requestGuardSerializedObjects);
            $removed += $markup;
            // getParam() reads query, post and route parameters; $_REQUEST mirrors them.
            if ($checkoutValues && !\in_array($prefix, ['cookie', 'server'], true)) {
                [$values, $found] = CheckoutReturnValues::clean($values, $prefix);
                $removed = $found + $removed;
            }

            return [$values, $removed];
        };
    }

    /**
     * Controller and action names come from the URL; anything other than a
     * plain name is not logged, it could be the removed value itself.
     *
     * @param mixed $name
     */
    private static function routePart($name): string
    {
        return \is_string($name) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1 ? $name : '[other]';
    }
}
