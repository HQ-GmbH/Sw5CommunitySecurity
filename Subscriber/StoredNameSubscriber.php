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

use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Events;
use LogicException;
use Psr\Log\LoggerInterface;
use Shopware\Models\Article\Esd;
use Shopware\Models\Payment\Payment;
use Sw5CommunitySecurity\Components\Config\PluginConfigProvider;
use Sw5CommunitySecurity\Components\FieldGuard\InvalidNameException;
use Sw5CommunitySecurity\Components\FieldGuard\StoredNames;
use Sw5CommunitySecurity\Components\Messages\MessageFormatter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module "Backend access": names that are stored with a record and later used
 * as table or file name (backend, REST API and plugins alike). Existing values
 * do not block other changes of the record.
 */
final class StoredNameSubscriber implements EventSubscriber
{
    /**
     * @readonly
     */
    private ContainerInterface $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    /**
     * @return list<string>
     */
    public function getSubscribedEvents(): array
    {
        return [Events::prePersist, Events::preUpdate];
    }

    /**
     * The event argument classes differ between the Doctrine versions of
     * Shopware 5.6 and 5.7; both provide getObject().
     */
    public function prePersist(object $args): void
    {
        $this->inspect($args);
    }

    public function preUpdate(object $args): void
    {
        $this->inspect($args);
    }

    private function inspect(object $args): void
    {
        $entity = method_exists($args, 'getObject') ? $args->getObject() : null;
        if ($entity instanceof Payment) {
            $field = 'table';
            $value = (string) $entity->getTable();
            $valid = $value === '' || StoredNames::isTable($value);
        } elseif ($entity instanceof Esd) {
            $field = 'file';
            $value = (string) $entity->getFile();
            $valid = StoredNames::isRelativeFile($value);
        } else {
            return;
        }

        $changes = method_exists($args, 'getEntityChangeSet') ? $args->getEntityChangeSet() : null;
        if ($valid || (\is_array($changes) && !isset($changes[$field]))) {
            return;
        }

        $config = $this->container->get(PluginConfigProvider::class);
        $formatter = $this->container->get(MessageFormatter::class);
        if (!$config instanceof PluginConfigProvider || !$formatter instanceof MessageFormatter) {
            throw new LogicException('Plugin services not available.');
        }
        if (!$config->getForDefaultShop()->backendAccessGuardEnabled) {
            return;
        }

        $logger = $this->container->get('sw5_community_security.logger');
        if ($logger instanceof LoggerInterface) {
            $logger->warning('Record with an invalid technical name was rejected.', ['field' => $field]);
        }

        throw new InvalidNameException($formatter->format(
            'name_rejected',
            'Community Security Guard: The technical name contains characters that are not allowed ([field]).',
            ['field' => $field],
        ));
    }
}
