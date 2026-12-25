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

namespace Sw5CommunitySecurity\Components\Secret;

use Enlight_Components_Db_Adapter_Pdo_Mysql;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Random secret of this installation, in the plugin's own table (created on
 * install and update, dropped on uninstall unless the data is kept). Every
 * purpose gets a value of its own, derived from the stored one. The database
 * is fetched on first use, see DbLoginTokenStore.
 */
final class InstallationSecret
{
    public const TABLE = 's_plugin_sw5cs_secret';

    public const CREATE_TABLE = 'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
        `id` TINYINT UNSIGNED NOT NULL,
        `secret` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const DROP_TABLE = 'DROP TABLE IF EXISTS `' . self::TABLE . '`';

    private const ROW_ID = 1;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    private ?string $secret = null;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    public function get(string $purpose): string
    {
        if ($this->secret === null) {
            $this->secret = $this->read() ?? $this->create();
        }

        return hash_hmac('sha256', $purpose, $this->secret);
    }

    /**
     * Two requests may create it at the same time: the first one wins, both read it again.
     */
    private function create(): string
    {
        $this->db()->query('INSERT IGNORE INTO `' . self::TABLE . '` (`id`, `secret`) VALUES (?, ?)', [self::ROW_ID, bin2hex(random_bytes(32))]);
        $secret = $this->read();
        if ($secret === null) {
            throw new RuntimeException('The secret of the installation could not be stored.');
        }

        return $secret;
    }

    private function read(): ?string
    {
        $secret = $this->db()->fetchOne('SELECT `secret` FROM `' . self::TABLE . '` WHERE `id` = ?', [self::ROW_ID]);

        return \is_string($secret) && $secret !== '' ? $secret : null;
    }

    private function db(): Enlight_Components_Db_Adapter_Pdo_Mysql
    {
        $db = $this->container->get('db');
        if (!$db instanceof Enlight_Components_Db_Adapter_Pdo_Mysql) {
            throw new RuntimeException('The Shopware database adapter is not available.');
        }

        return $db;
    }
}
