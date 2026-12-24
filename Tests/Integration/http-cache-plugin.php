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

/*
 * Switches Shopware's own plugin "Frontendcache (HttpCache)" on or off in the
 * test shop. A fresh installation has it installed but not active, and the
 * console cannot activate this legacy plugin by name, so the flag is set in
 * the database. Shopware's caches must be cleared afterwards.
 *
 * Uses DBAL methods available in Shopware 5.6 (DBAL 2.6) and 5.7 (DBAL 2.13).
 *
 * Usage: php Tests/Integration/http-cache-plugin.php <shopware-root> on|off
 */

if ($argc !== 3 || !is_file($argv[1] . '/autoload.php') || !\in_array($argv[2], ['on', 'off'], true)) {
    fwrite(STDERR, "Usage: php http-cache-plugin.php <shopware-root> on|off\n");
    exit(2);
}

$shopwareRoot = realpath($argv[1]);
chdir($shopwareRoot);
require $shopwareRoot . '/autoload.php';

$kernel = new Shopware\Kernel('production', false);
$kernel->boot();
$connection = $kernel->getContainer()->get('dbal_connection');

$connection->executeUpdate(
    "UPDATE s_core_plugins SET active = ? WHERE name = 'HttpCache' AND namespace = 'Core' AND installation_date IS NOT NULL",
    [$argv[2] === 'on' ? 1 : 0],
);
$active = $connection->fetchColumn("SELECT active FROM s_core_plugins WHERE name = 'HttpCache' AND namespace = 'Core'");
if ((string) $active !== ($argv[2] === 'on' ? '1' : '0')) {
    fwrite(STDERR, "FAIL: HttpCache plugin could not be switched {$argv[2]}.\n");
    exit(1);
}

echo "  ok: HttpCache plugin {$argv[2]}\n";
