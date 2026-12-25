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
use Enlight_Event_EventArgs;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\OutputEscape\MailAddressText;

/**
 * Module "Text output" (plugin setting "outputEscapeEnabled"): addresses in
 * the order mail (engine/Shopware/Core/sOrder.php, sendMail()).
 */
final class OrderMailSubscriber implements SubscriberInterface
{
    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    public function __construct(DefaultShopConfigSource $config)
    {
        $this->config = $config;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return ['Shopware_Modules_Order_SendMail_FilterContext' => 'onFilterContext'];
    }

    /**
     * @return mixed
     */
    public function onFilterContext(Enlight_Event_EventArgs $args)
    {
        $context = $args->getReturn();

        return \is_array($context) && $this->config->getForDefaultShop()->outputEscapeEnabled
            ? MailAddressText::clean($context)
            : $context;
    }
}
