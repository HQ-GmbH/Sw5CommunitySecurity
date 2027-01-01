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
use Sw5CommunitySecurity\Components\BackendAccess\BackendToken;
use Sw5CommunitySecurity\Components\BackendAccess\EntityRights;
use Sw5CommunitySecurity\Components\BackendAccess\MailExampleData;
use Sw5CommunitySecurity\Components\BackendAccess\PhpInfoReport;
use Sw5CommunitySecurity\Components\BackendAccess\ResponseFields;
use Sw5CommunitySecurity\Components\BackendAccess\SnippetSorting;
use Sw5CommunitySecurity\Components\BackendAccess\UserSecrets;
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
 * - Lists and searches do not return login data of users (UserSecrets) and
 *   cannot be filtered or sorted by it.
 * - Generic searches need the right for the model (EntityRights), addresses
 *   those of the customer module.
 */
final class BackendAccessSubscriber implements SubscriberInterface
{
    /**
     * Listeners run in ascending order; the core listeners start at 0.
     */
    private const AFTER_CORE = 1000;

    /**
     * Another listener of the same action must not answer first.
     */
    private const BEFORE_OTHERS = -1000;

    private const CUSTOMER_READ = [['customer', 'read'], ['customer', 'detail']];

    /**
     * Actions that change addresses => rights, one of them is enough.
     */
    private const CUSTOMER_ACTIONS = [
        'create' => [['customer', 'create'], ['customer', 'update']],
        'update' => [['customer', 'update']],
        'syncattribute' => [['customer', 'create'], ['customer', 'update']],
        'delete' => [['customer', 'update'], ['customer', 'delete']],
    ];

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

    /**
     * @readonly
     */
    private BackendToken $token;

    public function __construct(DefaultShopConfigSource $config, BackendRights $rights, ContainerInterface $container, BackendToken $token)
    {
        $this->token = $token;
        $this->config = $config;
        $this->rights = $rights;
        $this->container = $container;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Backend_Order' => 'onFileRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Log' => 'onFileRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Mail' => 'onMailRequest',
            'Enlight_Controller_Action_PreDispatch_Backend_Snippet' => 'onSnippetList',
            'Enlight_Controller_Action_PreDispatch_Backend_Base' => ['onUserList', self::AFTER_CORE],
            'Enlight_Controller_Action_PreDispatch_Backend_Config' => ['onUserList', self::AFTER_CORE],
            'Enlight_Controller_Action_Backend_Search_search' => ['onSearch', self::BEFORE_OTHERS],
            'Enlight_Controller_Action_Backend_EntitySearch_search' => ['onSearch', self::BEFORE_OTHERS],
            'Enlight_Controller_Action_Backend_Address_list' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_detail' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_create' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_update' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_delete' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_syncAttribute' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_reloadAssociation' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_Address_searchAssociation' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_CustomerQuickView_reloadAssociation' => 'onCustomerData',
            'Enlight_Controller_Action_Backend_CustomerQuickView_searchAssociation' => 'onCustomerData',
            'Enlight_Controller_Action_PostDispatch_Backend_EntitySearch' => 'onAnswer',
            'Enlight_Controller_Action_PostDispatch_Backend_Base' => 'onAnswer',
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

        if ($action === 'createdocument' && !(bool) $request->getParam('preview', false) && !$this->token->isValid($request)) {
            throw new CSRFTokenValidationException('The provided CSRF token is invalid.');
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

    public function onUserList(Enlight_Controller_ActionEventArgs $args): void
    {
        if ($this->isEnabled()) {
            $this->removeSecretConditions($args->getRequest());
        }
    }

    /**
     * Generic searches for any model (Search and EntitySearch). Without the
     * right for the model the result is empty, like in the search field of the
     * backend (Search::indexAction()). Records that a selection field already
     * contains are answered with their id only.
     */
    public function onSearch(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        $entity = $request !== null ? self::searchedEntity($request) : '';
        if ($request === null || $entity === '' || !$this->isEnabled()) {
            return null;
        }

        if (!UserSecrets::isClassName($entity)) {
            return $this->answer($args, ['success' => false, 'data' => [], 'total' => 0]);
        }
        if (!$this->rights->hasOneOf(EntityRights::forEntity($entity))) {
            $selected = array_merge(EntityRights::placeholders($request->getParam('ids')), EntityRights::placeholders($request->getParam('id')));

            return $this->answer($args, ['success' => true, 'data' => $selected, 'total' => \count($selected)]);
        }

        // The term is compared with all text fields of the model, so backend
        // users are listed without it.
        if (UserSecrets::isBackendUser($entity)) {
            $request->setParam('query', '');
        }
        $this->removeSecretConditions($request);

        return null;
    }

    /**
     * Customer data in controllers without a check of their own; only the
     * customer module uses them.
     */
    public function onCustomerData(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        $action = $request !== null ? RouteName::normalize((string) $request->getActionName()) : '';
        if (!$this->isEnabled() || $this->rights->hasOneOf(self::CUSTOMER_ACTIONS[$action] ?? self::CUSTOMER_READ)) {
            return null;
        }

        return $this->answer($args, ['success' => false, 'data' => [], 'total' => 0, 'error' => 'Insufficient Permissions', 'message' => 'Insufficient Permissions']);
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
        $entity = self::searchedEntity($request);
        $secrets = \in_array($controller, ['search', 'entitysearch', 'base'], true) ? UserSecrets::FIELDS : [];

        if (($controller === 'shipping' || stripos($entity, 'Dispatch') !== false) && !$this->rights->has('shipping', 'sql_rule')) {
            return array_merge($secrets, self::SHIPPING_SQL);
        }
        $isMailTemplate = $controller === 'mail' || ($controller === 'order' && RouteName::normalize((string) $request->getActionName()) === 'getmailtemplates');
        if (($isMailTemplate || stripos($entity, 'Mail') !== false) && !$this->rights->has('customer', 'update')) {
            return array_merge($secrets, self::MAIL_CONTEXT);
        }

        return $secrets;
    }

    private static function searchedEntity(Enlight_Controller_Request_Request $request): string
    {
        $parameter = ['search' => 'entity', 'entitysearch' => 'model'][RouteName::normalize((string) $request->getControllerName())] ?? null;
        $entity = $parameter !== null ? $request->getParam($parameter) : null;

        return \is_string($entity) ? $entity : '';
    }

    private function removeSecretConditions(Enlight_Controller_Request_Request $request): void
    {
        foreach (['filter', 'filters', 'sort', 'sorts'] as $name) {
            $entries = $request->getParam($name);
            $clean = \is_array($entries) ? UserSecrets::withoutConditions($entries) : $entries;
            if ($clean !== $entries) {
                $request->setParam($name, $clean);
            }
        }
    }

    /**
     * Answers instead of the action.
     *
     * @param array<string, mixed> $answer
     */
    private function answer(Enlight_Event_EventArgs $args, array $answer): bool
    {
        $controller = ActionEvent::controller($args);
        // Shopware 5.6 declares View() as nullable.
        $view = $controller !== null ? $controller->View() : null;
        if ($view !== null) {
            $view->assign($answer);
        }

        return true;
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->backendAccessGuardEnabled;
    }
}
