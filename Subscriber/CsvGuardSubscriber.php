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
use Enlight_Hook_HookArgs;
use Enlight_Hook_Proxy;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\CsvGuard\CsvFormulaGuard;

/**
 * Module "CSV exports" (plugin setting "csvGuardEnabled", default on): the
 * exports of statistics, partners and vouchers contain texts of visitors
 * (search terms, referrers, names). Their output is collected and cells that
 * a spreadsheet program would run as a formula are marked as text.
 */
final class CsvGuardSubscriber implements SubscriberInterface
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
        return [
            'Shopware_Controllers_Backend_Analytics::exportCSV::replace' => 'onExport',
            'Shopware_Controllers_Backend_Partner::downloadStatisticAction::replace' => 'onExport',
            'Shopware_Controllers_Backend_Voucher::exportVoucherCodeAction::replace' => 'onExport',
        ];
    }

    public function onExport(Enlight_Hook_HookArgs $args): void
    {
        $subject = $args->getSubject();
        if (!$subject instanceof Enlight_Hook_Proxy) {
            return;
        }

        if (!$this->config->getForDefaultShop()->csvGuardEnabled) {
            $args->setReturn($subject->executeParent($args->getMethod(), $args->getArgs()));

            return;
        }

        $output = '';
        ob_start();
        try {
            $args->setReturn($subject->executeParent($args->getMethod(), $args->getArgs()));
        } finally {
            $output = (string) ob_get_clean();
        }

        echo CsvFormulaGuard::text($output);
    }
}
