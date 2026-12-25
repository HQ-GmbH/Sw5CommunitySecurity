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
 * Records for the checks of the modules "REST API hardening" and "Links and
 * codes": a backend role without rights with a user, two confirmation codes,
 * a newsletter and shopping worlds.
 *
 *  - "add": writes them and prints them as shell variables.
 *  - "remove": removes exactly these records again.
 *  - "code <hash>": prints 1 if the confirmation code is still stored, else 0.
 *  - "address": prints how often the newsletter address of the fixture is stored.
 *  - "sign <address> <newsletter>": prints the signed value of a newsletter link.
 *
 * Uses DBAL methods available in Shopware 5.6 (DBAL 2.6) and 5.7 (DBAL 2.13).
 *
 * Usage: php Tests/Integration/guard-fixture.php <shopware-root> add|remove|address|code <hash>|sign <address> <newsletter>
 */

use Sw5CommunitySecurity\Components\LinkGuard\NewsletterLinks;
use Sw5CommunitySecurity\Components\Secret\InstallationSecret;

const FIXTURE_NAME = 'sw5cs-guard-fixture';
const FIXTURE_ADDRESS = 'sw5cs-guard-fixture@example.org';
const FIXTURE_CODES = ['sw5cs-fixture-password' => 'swPassword', 'sw5cs-fixture-newsletter' => 'swNewsletter'];

$mode = $argv[2] ?? '';
$arguments = ['add' => 3, 'remove' => 3, 'address' => 3, 'code' => 4, 'sign' => 5];
if (!isset($arguments[$mode]) || $argc !== $arguments[$mode] || !is_file($argv[1] . '/autoload.php')) {
    fwrite(STDERR, "Usage: php guard-fixture.php <shopware-root> add|remove|address|code <hash>|sign <address> <newsletter>\n");
    exit(2);
}

$shopwareRoot = realpath($argv[1]);
chdir($shopwareRoot);
require $shopwareRoot . '/autoload.php';

$kernel = new Shopware\Kernel('production', false);
$kernel->boot();
$connection = $kernel->getContainer()->get('dbal_connection');

if ($mode === 'code') {
    echo (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_core_optin WHERE hash = ?', [$argv[3]]), \PHP_EOL;
    exit(0);
}

if ($mode === 'address') {
    echo (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_campaigns_mailaddresses WHERE email = ?', [FIXTURE_ADDRESS]), \PHP_EOL;
    exit(0);
}

if ($mode === 'sign') {
    // The secret is created by the plugin; the service is private, so it is read like the plugin does.
    $secret = hash_hmac('sha256', 'newsletter-link', (string) $connection->fetchColumn('SELECT secret FROM ' . InstallationSecret::TABLE . ' WHERE id = 1'));
    echo (new NewsletterLinks($secret))->sign((int) $argv[3], (int) $argv[4]), \PHP_EOL;
    exit(0);
}

$connection->executeUpdate('DELETE FROM s_core_auth WHERE username = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_core_auth_roles WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_campaigns_mailings WHERE subject = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_emotion WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_campaigns_mailaddresses WHERE email = ?', [FIXTURE_ADDRESS]);
$connection->executeUpdate('DELETE FROM s_statistics_search WHERE searchterm LIKE ?', ['%' . FIXTURE_NAME . '%']);
foreach (array_keys(FIXTURE_CODES) as $hash) {
    $connection->executeUpdate('DELETE FROM s_core_optin WHERE hash = ?', [$hash]);
}
if ($mode === 'remove') {
    exit(0);
}

// Some columns have no default value.
$connection->executeQuery("SET SESSION sql_mode = ''");
$now = date('Y-m-d H:i:s');

$connection->insert('s_core_auth_roles', ['name' => FIXTURE_NAME, 'description' => '', 'source' => 'custom', 'enabled' => 1, 'admin' => 0]);
$roleId = $connection->lastInsertId();
$apiKey = bin2hex(random_bytes(20));
$connection->insert('s_core_auth', [
    'roleID' => $roleId, 'username' => FIXTURE_NAME, 'password' => password_hash(bin2hex(random_bytes(16)), \PASSWORD_BCRYPT), 'encoder' => 'bcrypt',
    'apiKey' => $apiKey, 'localeID' => 1, 'name' => FIXTURE_NAME, 'email' => 'fixture@example.org', 'active' => 1,
]);
foreach (FIXTURE_CODES as $hash => $type) {
    $connection->insert('s_core_optin', ['type' => $type, 'datum' => $now, 'hash' => $hash, 'data' => serialize([])]);
}
// "groups" is a reserved word in MySQL 8.
$connection->insert('s_campaigns_mailings', [
    'datum' => $now, '`groups`' => '', 'subject' => FIXTURE_NAME, 'sendermail' => 'fixture@example.org', 'sendername' => FIXTURE_NAME,
    'plaintext' => 0, 'templateID' => 1, 'languageID' => 1, 'status' => 1, 'publish' => 1,
]);
$mailingId = $connection->lastInsertId();
$connection->insert('s_campaigns_mailaddresses', ['customer' => 0, 'groupID' => 1, 'email' => FIXTURE_ADDRESS, 'lastmailing' => 0, 'lastread' => 0]);
$connection->insert('s_statistics_search', ['datum' => $now, 'searchterm' => '=' . FIXTURE_NAME . '()', 'results' => 0, 'shop_id' => 1]);

$emotions = [];
foreach (['off' => 0, 'on' => 1] as $name => $active) {
    // "rows" is a reserved word in MySQL 8.
    $connection->executeUpdate(
        'INSERT INTO s_emotion (active, name, cols, cell_spacing, cell_height, article_height, `rows`, userID, create_date, modified, template_id, device, mode, position)
         VALUES (?, ?, 4, 10, 185, 2, 20, 1, ?, ?, 1, ?, ?, 1)',
        [$active, FIXTURE_NAME, $now, $now, '0,1,2,3,4', 'fluid'],
    );
    $emotions[$name] = $connection->lastInsertId();
}

echo "fixture_user='" . FIXTURE_NAME . "'\nfixture_key='{$apiKey}'\nfixture_mailing='{$mailingId}'\nfixture_address='" . FIXTURE_ADDRESS . "'\nfixture_emotion_off='{$emotions['off']}'\nfixture_emotion_on='{$emotions['on']}'\n";
