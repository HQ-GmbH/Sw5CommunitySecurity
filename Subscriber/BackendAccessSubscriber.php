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

use Doctrine\ORM\EntityManagerInterface;
use Enlight\Event\SubscriberInterface;
use Enlight_Controller_ActionEventArgs;
use Enlight_Controller_Request_Request;
use Enlight_Event_EventArgs;
use Shopware\Components\CSRFTokenValidationException;
use Shopware\Models\Mail\Mail;
use Sw5CommunitySecurity\Components\BackendAccess\BackendRights;
use Sw5CommunitySecurity\Components\BackendAccess\MailExampleData;
use Sw5CommunitySecurity\Components\BackendAccess\PhpInfoReport;
use Sw5CommunitySecurity\Components\BackendAccess\ResponseFields;
use Sw5CommunitySecurity\Components\BackendAccess\SnippetSorting;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FieldGuard\RouteName;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module "Backend access" (plugin setting "backendAccessGuardEnabled",
 * default on): backend answers contain only what the role may see, and
 * confidential files are not kept in caches.
 *
 * - Creating a document needs the CSRF token of the session. The preview
 *   stays possible without it: the backend opens it as a plain link, and it
 *   stores nothing.
 * - Documents and log files are sent with "private, no-store".
 * - Shipping costs: own SQL conditions only with the right shipping/sql_rule,
 *   which Shopware also requires for saving them.
 * - Mail templates: roles without the right customer/update see example
 *   values instead of the data of the last mail.
 * - PHP info without environment and request values.
 * - Snippet list: sorting only by the columns of the list.
 */
final class BackendAccessSubscriber implements SubscriberInterface
{
    private const TOKEN_HEADER = 'X-CSRF-Token';
    private const TOKEN_PARAMETER = '__csrf_token';

    private const PRIVATE_FILES = ['openpdf', 'createdocument', 'mergedocuments', 'downloadlogfile'];

    private const SHIPPING_SQL = ['bindSql', 'calculationSql'];

    private const MAIL_CONTEXT = ['context'];

    /**
     * Mail actions that work with the stored variables => parameter with the id.
     */
    private const MAIL_ACTIONS = ['getmails' => 'id', 'verifysmarty' => 'id', 'getmailvariables' => 'mailId'];

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private BackendRights $rights;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(DefaultShopConfigSource $config, BackendRights $rights, ContainerInterface $container)
    {
        $this->config = $config;
        $this->rights = $rights;
        $this->container = $container;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Backend_Order' => 'onFileRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Log' => 'onFileRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Mail' => 'onMailRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Snippet' => 'onSnippetList',
            'Enlight_Controller_Action_PostDispatch_Backend_Mail' => 'onAnswer',
            'Enlight_Controller_Action_PostDispatch_Backend_Order' => 'onAnswer',
            'Enlight_Controller_Action_PostDispatch_Backend_Shipping' => 'onAnswer',
            'Enlight_Controller_Action_PostDispatch_Backend_Search' => 'onAnswer',
            'Enlight_Controller_Action_Backend_Systeminfo_info' => 'onPhpInfo',
        ];
    }

    /**
     * @throws CSRFTokenValidationException
     */
    public function onFileRequest(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $action = RouteName::normalize((string) $request->getActionName());
        if (!\in_array($action, self::PRIVATE_FILES, true) || !$this->isEnabled()) {
            return;
        }

        if ($action === 'createdocument' && !(bool) $request->getParam('preview', false)) {
            $this->checkToken($request);
        }

        // The core sets "public" while the action runs and partly sends or exits there.
        header_register_callback(static function (): void {
            header_remove('Cache-Control');
            header('Cache-Control: private, no-store');
        });
    }

    /**
     * The entity is loaded before the action, which then gets the same object
     * from the entity manager.
     */
    public function onMailRequest(Enlight_Controller_ActionEventArgs $args): void
    {
        // Asked here for onAnswer() as well: the action registers a shop.
        if (!$this->isEnabled() || $this->rights->has('customer', 'update')) {
            return;
        }

        $request = $args->getRequest();
        $parameter = self::MAIL_ACTIONS[RouteName::normalize((string) $request->getActionName())] ?? null;
        $id = $parameter !== null ? $request->getParam($parameter) : null;
        if (!\is_scalar($id) || (int) $id === 0) {
            return;
        }

        $entityManager = $this->container->get('models');
        $mail = $entityManager instanceof EntityManagerInterface ? $entityManager->find(Mail::class, (int) $id) : null;
        if (!$entityManager instanceof EntityManagerInterface || !$mail instanceof Mail) {
            return;
        }

        $mail->setContext(MailExampleData::from($mail->getContext()));
        // These actions only read; the stored variables must never be overwritten.
        $entityManager->getUnitOfWork()->markReadOnly($mail);
    }

    /**
     * Shopware has decoded the JSON parameters before this event.
     */
    public function onSnippetList(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $sorting = $request->getParam('sort');
        if ($sorting !== null && $this->isEnabled()) {
            $request->setParam('sort', SnippetSorting::clean($sorting));
        }
    }

    public function onAnswer(Enlight_Controller_ActionEventArgs $args): void
    {
        // Shopware 5.6 declares View() as nullable.
        $view = $args->getSubject()->View();
        $data = $view !== null ? $view->getAssign('data') : null;
        if ($view === null || !\is_array($data) || !$this->isEnabled()) {
            return;
        }

        $fields = $this->hiddenFields($args->getRequest());
        $clean = $fields !== [] ? ResponseFields::without($data, $fields) : $data;
        if ($clean !== $data) {
            $view->assign('data', $clean);
        }
    }

    public function onPhpInfo(Enlight_Event_EventArgs $args): ?bool
    {
        $controller = ActionEvent::controller($args);
        if ($controller === null || !$this->isEnabled()) {
            return null;
        }

        $controller->Front()->Plugins()->ViewRenderer()->setNoRender();
        echo PhpInfoReport::create();

        return true;
    }

    /**
     * @return list<string>
     */
    private function hiddenFields(Enlight_Controller_Request_Request $request): array
    {
        $controller = RouteName::normalize((string) $request->getControllerName());
        $entity = $controller === 'search' ? $request->getParam('entity') : null;
        $entity = \is_string($entity) ? $entity : '';

        if (($controller === 'shipping' || stripos($entity, 'Dispatch') !== false) && !$this->rights->has('shipping', 'sql_rule')) {
            return self::SHIPPING_SQL;
        }
        $isMailTemplate = $controller === 'mail' || ($controller === 'order' && RouteName::normalize((string) $request->getActionName()) === 'getmailtemplates');
        if (($isMailTemplate || stripos($entity, 'Mail') !== false) && !$this->rights->has('customer', 'update')) {
            return self::MAIL_CONTEXT;
        }

        return [];
    }

    /**
     * Same check as Shopware\Components\CSRFTokenValidator, which leaves this action out.
     *
     * @throws CSRFTokenValidationException
     */
    private function checkToken(Enlight_Controller_Request_Request $request): void
    {
        if ($this->container->hasParameter('shopware.csrfprotection.backend') && !(bool) $this->container->getParameter('shopware.csrfprotection.backend')) {
            return;
        }

        $session = $this->container->get('backendsession');
        $expected = \is_object($session) && method_exists($session, 'offsetGet') ? $session->offsetGet(self::TOKEN_HEADER) : null;
        $token = $request->getHeader(self::TOKEN_HEADER);
        if (!\is_string($token) || $token === '') {
            $token = $request->getParam(self::TOKEN_PARAMETER);
        }

        if (!\is_string($expected) || $expected === '' || !\is_string($token) || !hash_equals($expected, $token)) {
            throw new CSRFTokenValidationException('The provided CSRF token is invalid.');
        }
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->backendAccessGuardEnabled;
    }
}
