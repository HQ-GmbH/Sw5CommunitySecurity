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
use Shopware\Components\Password\Manager;
use Shopware_Components_Snippet_Manager;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\FormGuard\TextFields;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module "Forms" (plugin setting "formGuardEnabled", default on): answers of
 * storefront forms do not depend on whether an address is known.
 *
 * - Newsletter: signing off always gives the same answer.
 * - Notification for available products: an address that is already
 *   registered gets the same answer as a new one.
 * - Login: without a stored password to compare with, a password is hashed as
 *   well, so the duration is similar.
 * - Text fields sent as a list are emptied before Shopware reads them.
 */
final class FormGuardSubscriber implements SubscriberInterface
{
    private const SNIPPET_NAMESPACE = 'frontend/sw5_community_security/messages';

    /**
     * Codes of sAdmin::sNewsletterSubscription(): address not found, address deleted.
     */
    private const SIGN_OFF_CODES = [4, 5];
    private const CODE_DONE = 5;

    private const COMPARISONS = 2;

    /**
     * Session key of the core (spelling as in Frontend/Notification/Bootstrap.php).
     */
    private const SESSION_WAITING = 'sNotifcationArticleWaitingForOptInApprovement';

    /**
     * After the Notification plugin, which assigns the state of the session.
     */
    private const POST_DISPATCH_POSITION = 1000;

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private Shopware_Components_Snippet_Manager $snippets;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(DefaultShopConfigSource $config, Shopware_Components_Snippet_Manager $snippets, ContainerInterface $container)
    {
        $this->config = $config;
        $this->snippets = $snippets;
        $this->container = $container;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Frontend' => 'onStorefrontRequest',
            'Enlight_Controller_Action_PostDispatch_Frontend_Newsletter' => 'onAfterNewsletter',
            'Enlight_Controller_Action_PostDispatch_Frontend_Detail' => ['onAfterDetail', self::POST_DISPATCH_POSITION],
            'Shopware_Modules_Admin_Login_FilterResult' => 'onLoginResult',
        ];
    }

    public function onStorefrontRequest(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        $controller = (string) $request->getControllerName();
        $post = $request->getPost();
        $query = $request->getQuery();
        $postLists = \is_array($post) ? TextFields::lists($controller, $post) : [];
        $queryLists = \is_array($query) ? TextFields::lists($controller, $query) : [];
        if (($postLists === [] && $queryLists === []) || !$this->isEnabled()) {
            return;
        }

        foreach ($postLists as $field) {
            $request->setPost($field, '');
        }
        foreach ($queryLists as $field) {
            $request->setQuery($field, '');
        }
    }

    public function onAfterNewsletter(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        // Signing off as decided by Controllers/Frontend/Newsletter.php (loose comparison).
        if ($request->getPost('newsletter') === null || (string) self::scalar($request->getPost('subscribeToNewsletter')) === '1' || !$this->isEnabled()) {
            return;
        }

        // Shopware 5.6 declares View() as nullable.
        $view = $args->getSubject()->View();
        $status = $view !== null ? $view->getAssign('sStatus') : null;
        if ($view === null || !\is_array($status) || !\in_array($status['code'] ?? null, self::SIGN_OFF_CODES, true)) {
            return;
        }

        $view->assign('sStatus', [
            'code' => self::CODE_DONE,
            'message' => $this->snippets->getNamespace(self::SNIPPET_NAMESPACE)->get(
                'newsletter_sign_off',
                'If this email address was registered, it has now been removed.',
            ),
        ]);
    }

    public function onAfterDetail(Enlight_Controller_ActionEventArgs $args): void
    {
        $number = $args->getRequest()->getPost('notifyOrdernumber');
        $view = $args->getSubject()->View();
        if (!\is_string($number) || $number === '' || $view === null || $view->getAssign('NotifyAlreadyRegistered') !== true || !$this->isEnabled()) {
            return;
        }

        $view->assign('NotifyAlreadyRegistered', false);
        $view->assign('WaitingForOptInApprovement', true);

        // Like a new registration, so later pages do not show a difference either.
        $session = $this->container->get('session');
        if (\is_object($session) && method_exists($session, 'offsetGet') && method_exists($session, 'offsetSet')) {
            $waiting = $session->offsetGet(self::SESSION_WAITING);
            $waiting = \is_array($waiting) ? $waiting : [];
            $waiting[$number] = true;
            $session->offsetSet(self::SESSION_WAITING, $waiting);
        }
    }

    /**
     * After a failed login the event contains the stored hash if a password
     * was compared, otherwise the submitted password (sAdmin::sLogin()).
     *
     * @return mixed
     */
    public function onLoginResult(Enlight_Event_EventArgs $args)
    {
        $result = $args->getReturn();
        $password = $args->get('password');
        $errors = $args->get('error');
        if (!\is_string($password) || $password === '' || !\is_array($errors) || $errors === [] || !$this->isEnabled()) {
            return $result;
        }

        $front = $this->container->get('front');
        $request = \is_object($front) && method_exists($front, 'Request') ? $front->Request() : null;
        if (!\is_object($request) || !method_exists($request, 'getPost') || $request->getPost('password') !== $password) {
            return $result;
        }

        $encoder = $this->container->get('passwordencoder');
        if ($encoder instanceof Manager) {
            // The core compares a wrong password twice, see Password\Manager::isPasswordValid().
            for ($i = 0; $i < self::COMPARISONS; ++$i) {
                $encoder->encodePassword($password, $encoder->getDefaultPasswordEncoderName());
            }
        }

        return $result;
    }

    /**
     * @param mixed $value
     *
     * @return bool|float|int|string
     */
    private static function scalar($value)
    {
        return \is_scalar($value) ? $value : '';
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->formGuardEnabled;
    }
}
