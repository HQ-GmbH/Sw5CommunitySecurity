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
use Shopware\Components\Model\ModelManager;
use Shopware\Models\Order\Document\Document;
use Shopware_Components_Document;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module "Links and codes" (plugin setting "linkGuardEnabled"): random values
 * for codes and file names.
 *
 * - Voucher codes without a pattern (Controllers/Backend/Voucher.php,
 *   generateVoucherCodes()) are created with a pattern; the core fills
 *   patterns with random characters.
 * - The name of a new document file (Components/Document.php, saveDocument()).
 */
final class RandomCodeSubscriber implements SubscriberInterface
{
    /**
     * %s is a random letter, %d a random digit.
     */
    public const VOUCHER_PATTERN = '%s%s%s%d%s%s%s%d%s%s';

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(DefaultShopConfigSource $config, ContainerInterface $container)
    {
        $this->config = $config;
        $this->container = $container;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Shopware_Controllers_Backend_Voucher::generateVoucherCodes::before' => 'onGenerateVoucherCodes',
            'Shopware_Components_Document::saveDocument::after' => 'onSaveDocument',
        ];
    }

    public function onGenerateVoucherCodes(Enlight_Hook_HookArgs $args): void
    {
        // The core treats every empty value as "no pattern".
        if (!(bool) $args->get('codePattern') && $this->isEnabled()) {
            $args->set('codePattern', self::VOUCHER_PATTERN);
        }
    }

    /**
     * An existing document keeps the name of its file.
     */
    public function onSaveDocument(Enlight_Hook_HookArgs $args): void
    {
        $document = $args->getSubject();
        if (!$document instanceof Shopware_Components_Document || !$this->isEnabled()) {
            return;
        }

        $files = $this->container->get('shopware.filesystem.private');
        $models = $this->container->get('models');
        $hash = $document->_documentHash;
        $rowId = $document->_documentRowID;
        if (!\is_string($hash) || $hash === '' || !is_numeric($rowId) || !$models instanceof ModelManager
            || !\is_object($files) || !method_exists($files, 'has') || $files->has(\sprintf('documents/%s.pdf', $hash)) === true) {
            return;
        }

        $record = $models->find(Document::class, (int) $rowId);
        if (!$record instanceof Document || $record->getHash() !== $hash) {
            return;
        }

        $random = bin2hex(random_bytes(16));
        $record->setHash($random);
        $models->flush($record);
        $document->_documentHash = $random;
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->linkGuardEnabled;
    }
}
