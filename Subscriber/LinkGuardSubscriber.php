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
use Enlight_Controller_Response_ResponseHttp;
use Enlight_Event_EventArgs;
use Enlight_Hook_HookArgs;
use Psr\Log\LoggerInterface;
use Shopware_Components_Acl;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\Database\RowReader;
use Sw5CommunitySecurity\Components\Database\ShopHosts;
use Sw5CommunitySecurity\Components\LinkGuard\ConfirmationPurpose;
use Sw5CommunitySecurity\Components\LinkGuard\EmbeddedAddress;
use Sw5CommunitySecurity\Components\LinkGuard\EmotionVisibility;
use Sw5CommunitySecurity\Components\LinkGuard\NewsletterLinks;
use Sw5CommunitySecurity\Components\Secret\InstallationSecret;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Zend_Acl_Role_Interface;

/**
 * Module "Links and codes" (plugin setting "linkGuardEnabled", default on):
 * addresses that are open without login.
 *
 * - Confirmation codes are only accepted for their purpose (ConfirmationPurpose).
 * - The newsletter in the browser (Backend/Newsletter, open without login)
 *   needs a link signed with the secret of the installation or a backend
 *   account with the right to read newsletters; a test mail needs the right to
 *   write them. Outgoing newsletters get the signed links through hooks on
 *   trackFilter() (HTML) and altFilter() (text). createHash() cannot be
 *   hooked: it declares no parameters, so a hook would lose them.
 * - Shopping worlds that are inactive or outside their period are not
 *   delivered by the widget (EmotionVisibility).
 * - Embedded payment pages on other servers do not get the session id of the
 *   customer (EmbeddedAddress).
 */
final class LinkGuardSubscriber implements SubscriberInterface
{
    /**
     * After the HttpCache plugin (399), see PageCacheSubscriber.
     */
    private const POST_DISPATCH_POSITION = 1000;

    private const NEWSLETTER = 'Shopware_Controllers_Backend_Newsletter';

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private InstallationSecret $secret;

    /**
     * @readonly
     */
    private RowReader $rows;

    /**
     * @readonly
     */
    private ShopHosts $shopHosts;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    private bool $isEmotionHidden = false;

    public function __construct(DefaultShopConfigSource $config, InstallationSecret $secret, RowReader $rows, ShopHosts $shopHosts, ContainerInterface $container, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->secret = $secret;
        $this->rows = $rows;
        $this->shopHosts = $shopHosts;
        $this->container = $container;
        $this->logger = $logger;
    }

    /**
     * @return array<string, string|array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PreDispatch_Frontend' => 'onStorefrontRequest',
            'Enlight_Controller_Action_Backend_Newsletter_view' => 'onNewsletterView',
            'Enlight_Controller_Action_Backend_Newsletter_mail' => 'onNewsletterMail',
            self::NEWSLETTER . '::trackFilter::after' => 'onNewsletterText',
            self::NEWSLETTER . '::altFilter::after' => 'onNewsletterText',
            'Enlight_Controller_Action_Widgets_Emotion_index' => 'onEmotion',
            'Enlight_Controller_Action_PostDispatch_Frontend_Checkout' => 'onCheckout',
            'Enlight_Controller_Action_PostDispatch_Widgets_Emotion' => ['onAfterEmotion', self::POST_DISPATCH_POSITION],
        ];
    }

    public function onCheckout(Enlight_Controller_ActionEventArgs $args): void
    {
        // Shopware 5.6 declares View() as nullable.
        $view = $args->getSubject()->View();
        $address = $view !== null ? $view->getAssign('sEmbedded') : null;
        if ($view !== null && \is_string($address) && $address !== '' && $this->isEnabled()) {
            $view->assign('sEmbedded', EmbeddedAddress::withoutForeignSession($address, $this->shopHosts->all()));
        }
    }

    public function onStorefrontRequest(Enlight_Controller_ActionEventArgs $args): void
    {
        $request = $args->getRequest();
        foreach (ConfirmationPurpose::forController((string) $request->getControllerName()) as [$parameter, $type]) {
            // Like the core, which also reads the parameter from cookies.
            $code = $request->get($parameter);
            if ($code === null || $code === '' || $code === ConfirmationPurpose::INVALID_CODE || !$this->isEnabled()) {
                continue;
            }

            if (\is_string($code)) {
                $row = $this->rows->fetchAll('SELECT type FROM s_core_optin WHERE hash = ?', [$code])[0] ?? null;
                // Unknown codes are handled by the core.
                if ($row === null || ($row['type'] ?? '') === $type) {
                    continue;
                }
                $this->logger->warning('A confirmation code was used for another purpose and not accepted.', ['controller' => $request->getControllerName()]);
            }

            $request->setParam($parameter, ConfirmationPurpose::INVALID_CODE);
        }
    }

    public function onNewsletterView(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null || !$this->isEnabled()) {
            return null;
        }

        // Preview in the backend
        if ((bool) $request->getParam('id')) {
            return $this->mayNewsletters('read') ? null : $this->rejectNewsletter();
        }

        $campaign = $request->getParam('campaign');
        $address = $request->getParam('mailaddress');
        $campaignId = is_numeric($campaign) ? (int) $campaign : 0;
        $addressId = is_numeric($address) ? (int) $address : 0;
        if (!$this->links()->isValid($request->getParam('hash'), $addressId, $campaignId)) {
            return $this->rejectNewsletter();
        }

        // The core compares the numbers after casting them as well.
        $request->setParam('hash', NewsletterLinks::coreHash($addressId, $campaignId));

        return null;
    }

    /**
     * Without an id the action is the cronjob.
     */
    public function onNewsletterMail(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null || !(bool) $request->getParam('id') || !$this->isEnabled()) {
            return null;
        }

        return $this->mayNewsletters('write') ? null : $this->rejectNewsletter();
    }

    /**
     * @return mixed
     */
    public function onNewsletterText(Enlight_Hook_HookArgs $args)
    {
        $text = $args->getReturn();

        return \is_string($text) && $this->isEnabled() ? $this->links()->rewrite($text) : $text;
    }

    public function onEmotion(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        $this->isEmotionHidden = false;
        if ($request === null || !$this->isEnabled()) {
            return null;
        }

        // Same conversion as in the core, which casts the value.
        $value = $request->getParam('emotionId');
        $id = \is_array($value) ? \count($value) > 0 : $value;
        $id = \is_scalar($id) ? (int) $id : 0;

        $row = $this->rows->fetchAll('SELECT active, valid_from, valid_to, preview_id FROM s_emotion WHERE id = ?', [$id])[0] ?? null;
        if ($row === null || EmotionVisibility::isVisible($row, date('Y-m-d H:i:s'))) {
            return null;
        }

        $this->isEmotionHidden = true;

        return true;
    }

    /**
     * The empty answer must not be stored: the world may become active later.
     */
    public function onAfterEmotion(Enlight_Controller_ActionEventArgs $args): void
    {
        $response = $args->getResponse();
        if (!$this->isEmotionHidden || !$response instanceof Enlight_Controller_Response_ResponseHttp) {
            return;
        }

        $this->isEmotionHidden = false;
        $response->headers->set('cache-control', 'private, no-cache', true);
        $response->headers->remove('x-shopware-allow-nocache');
        $response->headers->remove('x-shopware-cache-id');
    }

    private function rejectNewsletter(): bool
    {
        $this->logger->warning('A newsletter page was requested without a valid link or the required backend right.');

        return true;
    }

    private function mayNewsletters(string $privilege): bool
    {
        $auth = $this->container->get('auth');
        $identity = \is_object($auth) && method_exists($auth, 'getIdentity') ? $auth->getIdentity() : null;
        $acl = $this->container->get('acl');

        $role = \is_object($identity) ? ($identity->role ?? null) : null;

        return (\is_string($role) || $role instanceof Zend_Acl_Role_Interface) && $acl instanceof Shopware_Components_Acl
            && (!$acl->has('newslettermanager') || $acl->isAllowed($role, 'newslettermanager', $privilege));
    }

    private function links(): NewsletterLinks
    {
        return new NewsletterLinks($this->secret->get('newsletter-link'));
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->linkGuardEnabled;
    }
}
