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

use Doctrine\DBAL\DBALException;
use Doctrine\ORM\ORMException;
use Enlight\Event\SubscriberInterface;
use Enlight_Controller_ActionEventArgs;
use Enlight_Controller_EventArgs;
use Enlight_Controller_Request_Request;
use Enlight_Event_EventArgs;
use Error;
use PDOException;
use Psr\Log\LoggerInterface;
use Shopware\Components\Api\Exception\CustomValidationException;
use Shopware\Components\Api\Exception\PrivilegeException;
use Shopware_Components_Acl;
use Shopware_Controllers_Api_Rest;
use Sw5CommunitySecurity\Components\ApiGuard\ApiAnswer;
use Sw5CommunitySecurity\Components\ApiGuard\ApiPrivileges;
use Sw5CommunitySecurity\Components\ApiGuard\ApiUserName;
use Sw5CommunitySecurity\Components\ApiGuard\DownloadFileNames;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\UploadGuard\UploadInspector;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;
use Zend_Acl_Role_Interface;
use Zend_Db_Exception;

/**
 * Module "REST API hardening" (plugin setting "apiGuardEnabled", default on).
 *
 * - Enlight_Controller_Front_PreDispatch, after the core has authenticated the
 *   request (Plugins/Default/Core/RestApi/Bootstrap.php): the loaded account
 *   must be the one that logged in.
 * - Enlight_Controller_Action_PreDispatch_Api: requires the backend rights of
 *   ApiPrivileges, refuses filters and sortings by login data and download
 *   files with a name that is not allowed for uploads.
 * - Enlight_Controller_Action_PostDispatch_Api: removes login data of
 *   customers and stack traces from the answer.
 * - Enlight_Controller_Action_Api_Error_error: internal errors are answered
 *   without the message of the exception, which names tables, queries or files.
 *
 * Like the core, rights are only checked for accounts with a role.
 */
final class ApiGuardSubscriber implements SubscriberInterface
{
    private const AFTER_CORE = 100;

    private const HTTP_UNAUTHORIZED = 401;
    private const HTTP_INTERNAL_SERVER_ERROR = 500;

    private const UNCHECKED_CONTROLLERS = ['error', 'index'];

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
    private UploadInspector $uploadInspector;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(DefaultShopConfigSource $config, ContainerInterface $container, UploadInspector $uploadInspector, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->container = $container;
        $this->uploadInspector = $uploadInspector;
        $this->logger = $logger;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Front_PreDispatch' => ['onFrontPreDispatch', self::AFTER_CORE],
            'Enlight_Controller_Action_PreDispatch_Api' => 'onPreDispatch',
            'Enlight_Controller_Action_PostDispatch_Api' => 'onPostDispatch',
            'Enlight_Controller_Action_Api_Error_error' => 'onError',
        ];
    }

    public function onFrontPreDispatch(Enlight_Controller_EventArgs $args): void
    {
        $request = $args->getRequest();
        if ($request->getModuleName() !== 'api' || \in_array(strtolower((string) $request->getControllerName()), self::UNCHECKED_CONTROLLERS, true)
            || !$this->isEnabled()) {
            return;
        }

        $header = $request->getHeader('Authorization');
        $requested = \is_string($header) ? ApiUserName::fromHeader($header) : null;
        $identity = $this->identity();
        $loaded = $identity !== null && isset($identity->username) && \is_string($identity->username) ? $identity->username : null;
        if ($requested === null || $loaded === null || !ApiUserName::mayMatchOther($requested) || ApiUserName::isSame($requested, $loaded)) {
            return;
        }

        $request->setControllerName('error');
        $request->setActionName('noauth');
        $args->getResponse()->setStatusCode(self::HTTP_UNAUTHORIZED);
        $this->logger->warning('REST API request was rejected: the loaded account is not the one that logged in.');
    }

    /**
     * @throws PrivilegeException
     * @throws CustomValidationException
     */
    public function onPreDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $controller = (string) $request->getControllerName();
        if (\in_array(strtolower($controller), self::UNCHECKED_CONTROLLERS, true) || !$this->isEnabled()) {
            return;
        }

        foreach (['filter', 'sort'] as $parameter) {
            if (ApiAnswer::usesLoginData($request->getParam($parameter))) {
                $this->logger->warning('REST API request with a filter or sorting by login data was rejected.', ['controller' => $controller]);

                throw new CustomValidationException(\sprintf('The parameter "%s" contains a field that is not allowed.', $parameter));
            }
        }

        $this->checkPrivileges($request, $controller);

        if (DownloadFileNames::containsBlocked($request->getParams(), $this->uploadInspector)) {
            $this->logger->warning('REST API request with a download file that is not allowed was rejected.', ['controller' => $controller]);

            throw new CustomValidationException('The type of the download file is not allowed.');
        }
    }

    public function onPostDispatch(Enlight_Controller_ActionEventArgs $args): void
    {
        $controller = $args->getSubject();
        // Shopware 5.6 declares View() as nullable.
        $view = $controller->View();
        if (!$controller instanceof Shopware_Controllers_Api_Rest || $view === null || !$args->getRequest()->isDispatched() || !$this->isEnabled()) {
            return;
        }

        $data = $view->getAssign('data');
        if (!\is_array($data)) {
            return;
        }

        $clean = ApiAnswer::withoutLoginData($data);
        if (strncmp(strtolower((string) $args->getRequest()->getActionName()), 'batch', 5) === 0) {
            $clean = ApiAnswer::withoutTraces($clean);
        }
        if ($clean === $data) {
            return;
        }

        $view->assign('data', $clean);
        // Writes the answer again (Shopware_Controllers_Api_Rest::postDispatch()).
        $controller->postDispatch();
    }

    public function onError(Enlight_Event_EventArgs $args): ?bool
    {
        $controller = ActionEvent::controller($args);
        $view = $controller !== null ? $controller->View() : null;
        if ($controller === null || $view === null || !$this->isEnabled()) {
            return null;
        }

        $handler = $controller->Request()->getParam('error_handler');
        $exception = \is_object($handler) && isset($handler->exception) ? $handler->exception : null;
        if (!$exception instanceof Throwable || !self::isInternal($exception) || (bool) $controller->Front()->getParam('showException')) {
            return null;
        }

        // Without the message: it can contain values of the request.
        $this->logger->error('REST API request failed with an internal error.', [
            'exception' => \get_class($exception),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
        ]);
        $controller->Response()->setStatusCode(self::HTTP_INTERNAL_SERVER_ERROR);
        $view->assign(['success' => false, 'message' => 'Error message: The request could not be processed. Details are in the log of the shop.']);

        return true;
    }

    private static function isInternal(Throwable $exception): bool
    {
        return $exception instanceof Error
            || $exception instanceof PDOException
            || $exception instanceof DBALException
            || $exception instanceof ORMException
            || $exception instanceof Zend_Db_Exception;
    }

    private function checkPrivileges(Enlight_Controller_Request_Request $request, string $controller): void
    {
        $action = (string) $request->getActionName();
        $required = ApiPrivileges::required($controller, $action, self::translationTypes($request));
        $identity = $required !== [] ? $this->identity() : null;
        $role = $identity !== null ? ($identity->role ?? null) : null;
        $acl = $this->container->get('acl');
        if ((!\is_string($role) && !$role instanceof Zend_Acl_Role_Interface) || !$acl instanceof Shopware_Components_Acl) {
            return;
        }

        foreach ($required as [$resource, $privileges]) {
            if (!$acl->has($resource)) {
                continue;
            }
            foreach ($privileges as $privilege) {
                if ($acl->isAllowed($role, $resource, $privilege)) {
                    continue 2;
                }
            }

            $this->logger->warning('REST API request without the required backend right was rejected.', [
                'controller' => $controller,
                'action' => $action,
                'resource' => $resource,
                'privilege' => implode('|', $privileges),
            ]);

            throw new PrivilegeException(\sprintf('The role is not allowed to "%s" on resource "%s"', implode('" or "', $privileges), $resource));
        }
    }

    /**
     * Types of the translations in the request: a single one ("type") or a
     * list of translations (batch).
     *
     * @return list<string>
     */
    private static function translationTypes(Enlight_Controller_Request_Request $request): array
    {
        $types = [];
        $type = $request->getParam('type');
        if (\is_string($type)) {
            $types[] = $type;
        }

        $post = $request->getPost();
        foreach (\is_array($post) ? $post : [] as $entry) {
            if (\is_array($entry) && \array_key_exists('type', $entry)) {
                $types[] = \is_string($entry['type']) ? $entry['type'] : '';
            }
        }

        return array_values(array_unique($types));
    }

    private function identity(): ?object
    {
        if (!$this->container->initialized('auth')) {
            return null;
        }

        $auth = $this->container->get('auth');
        $identity = \is_object($auth) && method_exists($auth, 'getIdentity') ? $auth->getIdentity() : null;

        return \is_object($identity) ? $identity : null;
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->apiGuardEnabled;
    }
}
