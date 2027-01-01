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
use Enlight_Controller_Request_RequestHttp;
use Enlight_Event_EventArgs;
use Enlight_Hook_HookArgs;
use Enlight_Hook_Proxy;
use Psr\Log\LoggerInterface;
use Sw5CommunitySecurity\Components\BackendAccess\BackendRights;
use Sw5CommunitySecurity\Components\BackendAccess\BackendToken;
use Sw5CommunitySecurity\Components\BackendAccess\EntityRights;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FieldGuard\OwnRightFields;
use Sw5CommunitySecurity\Components\FieldGuard\RouteName;
use Sw5CommunitySecurity\Components\FieldGuard\StoredNames;
use Sw5CommunitySecurity\Components\Messages\MessageFormatter;

/**
 * Module "Backend access", input of backend modules:
 * - Documents are shown as HTML only with the CSRF token of the session;
 *   links open the PDF, as Shopware's own preview does.
 * - Names of content types and their fields become table and column names.
 * - Lists with a right of their own (OwnRightFields) need that right.
 * - The settings (Config controller) do not read or change backend users;
 *   Shopware's settings do not use this, the user administration has its own rights.
 * - The customer shown in the partner module is output as text.
 *
 * Names saved through Doctrine are checked in StoredNameSubscriber.
 */
final class BackendInputSubscriber implements SubscriberInterface
{
    /**
     * Listeners run in ascending order; the core listeners start at 0.
     */
    private const AFTER_CORE = 1000;

    /**
     * Another listener of the same action must not answer first.
     */
    private const BEFORE_OTHERS = -1000;

    /**
     * Name of the backend users in Config::getRepository().
     */
    private const BACKEND_USERS = 'auth';

    private const DOCUMENT_ACTIONS = ['document' => 'index', 'order' => 'createdocument'];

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
    private BackendToken $token;

    /**
     * @readonly
     */
    private MessageFormatter $formatter;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(DefaultShopConfigSource $config, BackendRights $rights, BackendToken $token, MessageFormatter $formatter, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->rights = $rights;
        $this->token = $token;
        $this->formatter = $formatter;
        $this->logger = $logger;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Backend_Document' => 'onDocument',
            'Enlight_Controller_Action_PreDispatch_Backend_Order' => 'onDocument',
            'Enlight_Controller_Action_Backend_ContentTypeManager_create' => 'onContentType',
            'Enlight_Controller_Action_Backend_ContentTypeManager_update' => 'onContentType',
            'Enlight_Controller_Action_Backend_Payment_createPayments' => 'onPayment',
            'Enlight_Controller_Action_Backend_Payment_updatePayments' => 'onPayment',
            'Enlight_Controller_Action_Backend_Config_getList' => 'onConfigRecord',
            'Enlight_Controller_Action_Backend_Config_getValues' => 'onConfigRecord',
            'Enlight_Controller_Action_Backend_Config_saveValues' => ['onConfigRecord', self::BEFORE_OTHERS],
            'Enlight_Controller_Action_Backend_Config_deleteValues' => 'onConfigRecord',
            'Enlight_Controller_Action_PreDispatch_Backend_Article' => ['onRecord', self::AFTER_CORE],
            'Enlight_Controller_Action_PreDispatch_Backend_Voucher' => ['onRecord', self::AFTER_CORE],
            'Enlight_Controller_Action_PreDispatch_Backend_Blog' => ['onRecord', self::AFTER_CORE],
            'Shopware_Controllers_Backend_Partner::mapCustomerAccountAction::replace' => 'onPartnerCustomer',
        ];
    }

    public function onDocument(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $action = self::DOCUMENT_ACTIONS[RouteName::normalize((string) $request->getControllerName())] ?? null;
        if ($action !== RouteName::normalize((string) $request->getActionName()) || $request->getParam('renderer') === null
            || !$this->isEnabled() || $this->token->isValid($request)) {
            return;
        }

        $request->setParam('renderer', 'pdf');
    }

    public function onContentType(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null || !$this->isEnabled()) {
            return null;
        }

        $post = $request->getPost();
        if (StoredNames::hasValidContentTypeNames($request->getParams()) && (!\is_array($post) || StoredNames::hasValidContentTypeNames($post))) {
            return null;
        }

        return $this->reject($args, 'internalName/name');
    }

    /**
     * Same rule as in StoredNameSubscriber, here with a message for the payment module.
     */
    public function onPayment(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        $table = $request !== null ? $request->getParam('table') : null;
        if ($table === null || $table === '' || (\is_string($table) && StoredNames::isTable($table)) || !$this->isEnabled()) {
            return null;
        }

        return $this->reject($args, 'table');
    }

    public function onConfigRecord(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        // Read like the action itself.
        if ($request === null || $request->get('_repositoryClass') !== self::BACKEND_USERS || !$this->isEnabled()) {
            return null;
        }

        $this->logger->warning('Access to backend users through the settings was rejected.');

        return $this->answer($args, $this->formatter->format(
            'backend_users_rejected',
            'Community Security Guard: Backend users can only be managed in the user administration.',
        ));
    }

    public function onRecord(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $rule = OwnRightFields::forRequest((string) $request->getControllerName(), (string) $request->getActionName());
        if ($rule === null || !$request instanceof Enlight_Controller_Request_RequestHttp || !$this->isEnabled()) {
            return;
        }

        [$field, $resource, $privilege] = $rule;
        $post = $request->request->all();
        $inQuery = OwnRightFields::keys($request->query->all(), $field);
        $inPost = OwnRightFields::keys($post, $field);
        $inParams = OwnRightFields::keys($request->getUserParams(), $field);
        if (($inQuery === [] && $inPost === [] && $inParams === []) || $this->rights->has($resource, $privilege)) {
            return;
        }

        foreach ($inQuery as $key) {
            $request->setQuery($key, null);
        }
        if ($inPost !== []) {
            $request->replacePost(array_diff_key($post, array_flip($inPost)));
        }
        foreach ($inParams as $key) {
            $request->setParam($key, null);
        }

        $this->logger->warning('Field was removed from a backend request: the role lacks the right for it.', ['field' => $field]);
    }

    public function onPartnerCustomer(Enlight_Hook_HookArgs $args): void
    {
        $subject = $args->getSubject();
        if (!$subject instanceof Enlight_Hook_Proxy) {
            return;
        }

        if (!$this->isEnabled()) {
            $args->setReturn($subject->executeParent($args->getMethod(), $args->getArgs()));

            return;
        }

        if (!$this->rights->hasOneOf(EntityRights::forEntity('Shopware\Models\Customer\Customer'))) {
            $id = $subject instanceof Enlight_Controller_Action ? $subject->Request()->getPost('mapCustomerAccountValue') : null;
            $selected = EntityRights::placeholders($id)[0] ?? null;
            if ($selected !== null) {
                echo $selected['label'] . '|' . $selected['id'];
            }

            return;
        }

        $output = '';
        ob_start();
        try {
            $args->setReturn($subject->executeParent($args->getMethod(), $args->getArgs()));
        } finally {
            $output = (string) ob_get_clean();
        }

        echo htmlspecialchars($output, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    private function reject(Enlight_Event_EventArgs $args, string $field): bool
    {
        $this->logger->warning('Invalid technical name was rejected in the backend.', ['field' => $field]);

        return $this->answer($args, $this->formatter->format(
            'name_rejected',
            'Community Security Guard: The technical name contains characters that are not allowed ([field]).',
            ['field' => $field],
        ));
    }

    /**
     * Answers instead of the action, so that the module shows the reason.
     */
    private function answer(Enlight_Event_EventArgs $args, string $message): bool
    {
        $controller = ActionEvent::controller($args);
        // Shopware 5.6 declares View() as nullable.
        $view = $controller !== null ? $controller->View() : null;
        if ($view !== null) {
            $view->assign(['success' => false, 'message' => $message, 'errorMsg' => $message]);
        }

        return true;
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->backendAccessGuardEnabled;
    }
}
