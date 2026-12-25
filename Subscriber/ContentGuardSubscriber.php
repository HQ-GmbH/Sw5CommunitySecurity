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
use Enlight_Event_EventArgs;
use Psr\Log\LoggerInterface;
use Shopware\Bundle\ContentTypeBundle\Controller\Api\ContentType as ApiContentType;
use Shopware\Bundle\ContentTypeBundle\Controller\Backend\ContentType as BackendContentType;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\PluginConfigProvider;
use Sw5CommunitySecurity\Components\ContentGuard\ContentGuard;
use Sw5CommunitySecurity\Components\ContentGuard\UnsafeContentException;
use Sw5CommunitySecurity\Components\FieldGuard\RouteName;

/**
 * Module "Content check", backend layer.
 *
 * Translations: the backend saves
 * them with plain SQL (Shopware_Components_Translation), not via Doctrine.
 * Every translated value is inspected; plain text never contains markup and
 * therefore passes.
 *
 * Returning true from "Enlight_Controller_Action_Backend_Translation_saveTranslation"
 * makes Shopware skip the action (notifyUntil): nothing is saved and the
 * backend shows the message.
 *
 * REST API: translations sent to /api/translations, and the "translations"
 * part of products, variants and categories, are written with plain SQL as
 * well (Shopware\Components\Api\Resource\Translation, Article, Category).
 * Listeners on "Enlight_Controller_Action_Api_<Controller>_<action>" reject
 * them before the action with status 400 and the message.
 *
 * Further backend write paths that bypass Doctrine and are therefore
 * inspected before the action:
 * - free text fields (AttributeData/saveData, DataPersister with plain DBAL),
 * - mass editing of products (ArticleList/createQueue, DQL bulk update),
 * - the translation import of shopping worlds (Emotion/importTranslations),
 * - entries of content types (backend and REST API).
 *
 * Shop pages: the shop pages module does not show error messages of
 * Site/saveSite; an Ext JS extension shows the content check's rejection.
 */
final class ContentGuardSubscriber implements SubscriberInterface
{
    /**
     * API controllers whose data contains translations, and the actions that write.
     */
    public const API_TRANSLATED_ENTITIES = ['Articles', 'Variants', 'Categories'];

    public const API_WRITE_ACTIONS = ['post', 'put', 'batch'];

    private const CONTENT_TYPE_WRITE_ACTIONS = ['create', 'update', 'post', 'put'];

    private const HTTP_BAD_REQUEST = 400;

    /**
     * @readonly
     */
    private PluginConfigProvider $configProvider;

    /**
     * @readonly
     */
    private ContentGuard $guard;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    /**
     * @readonly
     */
    private string $viewsDirectory;

    public function __construct(PluginConfigProvider $configProvider, ContentGuard $guard, LoggerInterface $logger, string $pluginDirectory)
    {
        $this->configProvider = $configProvider;
        $this->guard = $guard;
        $this->logger = $logger;
        $this->viewsDirectory = rtrim($pluginDirectory, '/') . '/Resources/views/';
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        $events = [
            'Enlight_Controller_Action_Backend_Translation_saveTranslation' => 'onSaveTranslation',
            'Enlight_Controller_Action_Backend_AttributeData_saveData' => 'onSaveAttributeData',
            'Enlight_Controller_Action_Backend_ArticleList_createQueue' => 'onCreateMassEditQueue',
            'Enlight_Controller_Action_Backend_Emotion_importTranslations' => 'onImportEmotionTranslations',
            'Enlight_Controller_Action_PreDispatch_Backend' => 'onSaveContentType',
            'Enlight_Controller_Action_PreDispatch_Api' => 'onSaveContentType',
            'Enlight_Controller_Action_PostDispatchSecure_Backend_Site' => 'onPostDispatchSite',
            'Enlight_Controller_Action_PostDispatchSecure_Backend_Index' => 'onPostDispatchIndex',
        ];

        foreach (self::API_WRITE_ACTIONS as $action) {
            $events['Enlight_Controller_Action_Api_Translations_' . $action] = 'onApiTranslations';
            foreach (self::API_TRANSLATED_ENTITIES as $controller) {
                $events['Enlight_Controller_Action_Api_' . $controller . '_' . $action] = 'onApiEntityTranslations';
            }
        }

        return $events;
    }

    /**
     * /api/translations: every value sent is inspected (plain text passes).
     */
    /**
     * Entries of content types are written with plain SQL
     * (ContentTypeBundle/Services/Repository.php). Their controllers are named
     * after the content type, so they are recognised by class. The exception
     * is shown like the ones of the Doctrine layer.
     *
     * @throws UnsafeContentException
     */
    public function onSaveContentType(Enlight_Controller_ActionEventArgs $args): void
    {
        $controller = $args->getSubject();
        $request = $args->getRequest();
        if ((!$controller instanceof BackendContentType && !$controller instanceof ApiContentType)
            || !\in_array(RouteName::normalize((string) $request->getActionName()), self::CONTENT_TYPE_WRITE_ACTIONS, true)
            || !$this->configProvider->getForCurrentShop()->contentGuardEnabled) {
            return;
        }

        $violations = $this->guard->findViolations($request->getParams());
        if ($violations === []) {
            return;
        }

        $this->logger->warning('Content check rejected editor content.', ['source' => 'content type', 'rules' => $violations]);

        throw new UnsafeContentException($this->guard->buildMessage($violations));
    }

    public function onApiTranslations(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        $post = $request !== null ? $request->getPost() : null;

        return \is_array($post) ? $this->rejectApi($args, $post, 'api:translations') : null;
    }

    /**
     * Products, variants, categories: only the "translations" part, which
     * bypasses Doctrine; the entity fields themselves are checked there.
     */
    public function onApiEntityTranslations(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null) {
            return null;
        }

        $translations = [];
        self::collectTranslations($request->getPost(), '', 0, $translations);

        return $this->rejectApi($args, $translations, 'api:' . strtolower((string) $request->getControllerName()));
    }

    /**
     * @param mixed                $value
     * @param array<string, mixed> $translations path => translation data
     */
    public static function collectTranslations($value, string $path, int $depth, array &$translations): void
    {
        if (!\is_array($value) || $depth > ContentGuard::MAX_DEPTH) {
            return;
        }

        foreach ($value as $key => $child) {
            $childPath = $path === '' ? (string) $key : $path . '.' . $key;
            if ($key === 'translations') {
                $translations[$childPath] = $child;

                continue;
            }
            self::collectTranslations($child, $childPath, $depth + 1, $translations);
        }
    }

    /**
     * Backend start page: the editor (TinyMCE) removes script from content
     * before loading it, also for content stored by other means (SQL,
     * existing content). Block "backend/base/header/javascript", as in
     * themes/Backend/ExtJs/backend/index/header.tpl of Shopware 5.6.10/5.7.20.
     */
    public function onPostDispatchIndex(Enlight_Controller_ActionEventArgs $args): void
    {
        $view = $args->getSubject()->View();
        if (strtolower((string) $args->getRequest()->getActionName()) !== 'index' || $view === null
            || !$this->configProvider->getForCurrentShop()->contentGuardEnabled) {
            return;
        }

        $view->addTemplateDir($this->viewsDirectory);
        $view->extendsTemplate('backend/sw5cs_content_guard/index/header.tpl');
    }

    public function onPostDispatchSite(Enlight_Controller_ActionEventArgs $args): void
    {
        $action = strtolower((string) $args->getRequest()->getActionName());
        $view = $args->getSubject()->View();
        if (($action !== 'index' && $action !== 'load') || $view === null) {
            return;
        }

        $view->addTemplateDir($this->viewsDirectory);
        $view->extendsTemplate('backend/sw5cs_content_guard/site/app.js');
    }

    public function onSaveTranslation(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null) {
            return null;
        }

        $data = $request->getParam('data', []);
        $type = $request->getParam('type');

        return $this->rejectBackend($args, \is_array($data) ? $data : ['data' => $data], 'backend:translation/' . (\is_string($type) ? $type : ''));
    }

    /**
     * Free text fields: every value is inspected (plain text passes).
     */
    public function onSaveAttributeData(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null) {
            return null;
        }

        $table = $request->getParam('_table');

        return $this->rejectBackend($args, $request->getParams(), 'backend:attributedata/' . (\is_string($table) ? $table : ''));
    }

    /**
     * Mass editing: the values of all operations (JSON) are inspected.
     */
    public function onCreateMassEditQueue(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null) {
            return null;
        }

        $operations = $request->getParam('operations');
        $decoded = \is_string($operations) ? json_decode($operations, true) : $operations;
        $fields = [];
        foreach (\is_array($decoded) ? $decoded : [] as $index => $operation) {
            $column = \is_array($operation) && \is_string($operation['column'] ?? null) ? $operation['column'] : (string) $index;
            $fields[$column] = \is_array($operation) ? ($operation['value'] ?? null) : $operation;
        }

        return $this->rejectBackend($args, $fields, 'backend:articlelist/createqueue');
    }

    public function onImportEmotionTranslations(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null) {
            return null;
        }

        return $this->rejectBackend(
            $args,
            TemplateGuardSubscriber::emotionTranslationFields($request->getParam('emotionTranslations')),
            'backend:emotion/importtranslations',
        );
    }

    /**
     * Returning true makes Shopware skip the action (notifyUntil); the
     * backend receives success=false and the message.
     *
     * @param array<array-key, mixed> $fields
     */
    private function rejectBackend(Enlight_Event_EventArgs $args, array $fields, string $source): ?bool
    {
        if ($fields === [] || !$this->configProvider->getForCurrentShop()->contentGuardEnabled) {
            return null;
        }

        $violations = $this->guard->findViolations($fields);
        if ($violations === []) {
            return null;
        }

        // Only source, field names and rules: never content, user names or addresses.
        $this->logger->warning('Content check rejected editor content.', ['source' => $source, 'rules' => $violations]);

        $controller = ActionEvent::controller($args);
        // Shopware 5.6 declares View() as nullable.
        $view = $controller !== null ? $controller->View() : null;
        if ($view !== null) {
            $view->assign(['success' => false, 'message' => $this->guard->buildMessage($violations)]);
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private function rejectApi(Enlight_Event_EventArgs $args, array $fields, string $source): ?bool
    {
        if ($fields === [] || !$this->configProvider->getForCurrentShop()->contentGuardEnabled) {
            return null;
        }

        $violations = $this->guard->findViolations($fields);
        if ($violations === []) {
            return null;
        }

        // Only source, field names and rules: never content, user names or addresses.
        $this->logger->warning('Content check rejected editor content.', ['source' => $source, 'rules' => $violations]);

        $controller = ActionEvent::controller($args);
        if ($controller !== null) {
            $controller->Response()->setStatusCode(self::HTTP_BAD_REQUEST);
            // Shopware 5.6 declares View() as nullable.
            $view = $controller->View();
            if ($view !== null) {
                $view->assign(['success' => false, 'message' => $this->guard->buildMessage($violations)]);
            }
        }

        return true;
    }
}
