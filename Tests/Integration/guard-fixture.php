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
 * Records for the checks of the modules "REST API hardening", "Backend access",
 * "Links and codes" and "Number ranges": a backend role without rights and one that may only
 * read mail templates and shipping costs, each with a user, two confirmation
 * codes, a newsletter, shopping worlds, a mail template, shipping costs, a form,
 * a number range, a canceled order and an order with a position of the customer of customer.php.
 *
 *  - "add": writes them and prints them as shell variables.
 *  - "remove": removes exactly these records again.
 *  - "code <hash>": prints 1 if the confirmation code is still stored, else 0.
 *  - "mail": prints 1 if the stored variables of the mail template are unchanged, else 0.
 *  - "increment": uses the next number of the number range, like the checkout.
 *  - "number": prints the current number of the number range.
 *  - "order": prints 1 if the canceled order got the current order number, else 0.
 *  - "lists": prints how many voucher codes and blog comments of the fixture are stored.
 *  - "article": prints "<articles>/<votes>" of the fixture, then removes them.
 *  - "reader-name": gives the reading user a name with an apostrophe and markup.
 *  - "customer-name", "customer-name-reset": first name of the customer with and without markup.
 *  - "address": prints how often the newsletter address of the fixture is stored.
 *  - "sign <address> <newsletter>": prints the signed value of a newsletter link.
 *
 * Uses DBAL methods available in Shopware 5.6 (DBAL 2.6) and 5.7 (DBAL 2.13).
 *
 * Usage: php Tests/Integration/guard-fixture.php <shopware-root> add|remove|address|lists|mail|increment|number|order|code <hash>|sign <address> <newsletter>
 */

use Sw5CommunitySecurity\Components\LinkGuard\NewsletterLinks;
use Sw5CommunitySecurity\Components\Secret\InstallationSecret;

const FIXTURE_NAME = 'sw5cs-guard-fixture';
const FIXTURE_READER = 'sw5cs-guard-reader';
const FIXTURE_DOCUMENT = 'sw5cs-guard-document';
const FIXTURE_ADDRESS = 'sw5cs-guard-fixture@example.org';
const FIXTURE_CODES = ['sw5cs-fixture-password' => 'swPassword', 'sw5cs-fixture-newsletter' => 'swNewsletter'];
const FIXTURE_CONTEXT = ['sUser' => ['firstname' => 'sw5cs-customer-marker', 'email' => 'sw5cs-customer-marker@example.org']];

$mode = $argv[2] ?? '';
$arguments = ['add' => 3, 'remove' => 3, 'address' => 3, 'lists' => 3, 'article' => 3, 'reader-name' => 3, 'customer-name' => 3, 'customer-name-reset' => 3, 'mail' => 3, 'increment' => 3, 'number' => 3, 'order' => 3, 'code' => 4, 'sign' => 5];
if (!isset($arguments[$mode]) || $argc !== $arguments[$mode] || !is_file($argv[1] . '/autoload.php')) {
    fwrite(STDERR, "Usage: php guard-fixture.php <shopware-root> add|remove|address|lists|mail|increment|number|order|code <hash>|sign <address> <newsletter>\n");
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

if ($mode === 'lists') {
    echo (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_emarketing_voucher_codes WHERE code = ?', [FIXTURE_NAME])
        + (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_blog_comments WHERE name = ?', [FIXTURE_NAME]), \PHP_EOL;
    exit(0);
}

$removeArticles = static function () use ($connection): void {
    foreach (['s_articles_vote', 's_articles_prices', 's_articles_details'] as $table) {
        $connection->executeUpdate('DELETE FROM ' . $table . ' WHERE articleID IN (SELECT id FROM s_articles WHERE name = ?)', [FIXTURE_NAME]);
    }
    $connection->executeUpdate('DELETE FROM s_articles WHERE name = ?', [FIXTURE_NAME]);
};

if ($mode === 'article') {
    echo (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_articles WHERE name = ?', [FIXTURE_NAME]), '/',
    (int) $connection->fetchColumn('SELECT COUNT(*) FROM s_articles_vote WHERE name = ?', [FIXTURE_NAME]), \PHP_EOL;
    $removeArticles();
    exit(0);
}

if ($mode === 'reader-name') {
    $connection->update('s_core_auth', ['name' => "O'Brien <i>sw5cs</i>"], ['username' => FIXTURE_READER]);
    exit(0);
}

if ($mode === 'customer-name' || $mode === 'customer-name-reset') {
    $connection->update('s_user', ['firstname' => $mode === 'customer-name' ? '<i>sw5cs</i>' : 'Test'], ['email' => 'sw5cs-integration@example.com']);
    exit(0);
}

if ($mode === 'mail') {
    $context = $connection->fetchColumn('SELECT context FROM s_core_config_mails WHERE name = ?', [FIXTURE_NAME]);
    echo (int) ($context === serialize(FIXTURE_CONTEXT)), \PHP_EOL;
    exit(0);
}

if ($mode === 'increment') {
    $kernel->getContainer()->get('shopware.number_range_incrementer')->increment(FIXTURE_NAME);
    exit(0);
}

if ($mode === 'number') {
    echo (int) $connection->fetchColumn('SELECT number FROM s_order_number WHERE name = ?', [FIXTURE_NAME]), \PHP_EOL;
    exit(0);
}

if ($mode === 'order') {
    echo (int) $connection->fetchColumn(
        "SELECT COUNT(*) FROM s_order o INNER JOIN s_order_number n ON n.name = 'invoice' AND n.number = o.ordernumber WHERE o.temporaryID = ? AND o.status = 1",
        [FIXTURE_NAME],
    ), \PHP_EOL;
    exit(0);
}

if ($mode === 'sign') {
    // The secret is created by the plugin; the service is private, so it is read like the plugin does.
    $secret = hash_hmac('sha256', 'newsletter-link', (string) $connection->fetchColumn('SELECT secret FROM ' . InstallationSecret::TABLE . ' WHERE id = 1'));
    echo (new NewsletterLinks($secret))->sign((int) $argv[3], (int) $argv[4]), \PHP_EOL;
    exit(0);
}

$connection->executeUpdate('DELETE FROM s_core_acl_roles WHERE roleID IN (SELECT id FROM s_core_auth_roles WHERE name = ?)', [FIXTURE_READER]);
foreach ([FIXTURE_NAME, FIXTURE_READER] as $name) {
    $connection->executeUpdate('DELETE FROM s_core_auth WHERE username = ?', [$name]);
    $connection->executeUpdate('DELETE FROM s_core_auth_roles WHERE name = ?', [$name]);
}
$connection->executeUpdate('DELETE FROM s_core_config_mails WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_premium_dispatch WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_cms_support_fields WHERE supportID IN (SELECT id FROM s_cms_support WHERE name = ?)', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_cms_support WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_campaigns_mailings WHERE subject = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_emotion WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_campaigns_mailaddresses WHERE email = ?', [FIXTURE_ADDRESS]);
$connection->executeUpdate('DELETE FROM s_order_number WHERE name = ?', [FIXTURE_NAME]);
foreach ([FIXTURE_NAME, FIXTURE_DOCUMENT] as $name) {
    foreach (['s_order_billingaddress', 's_order_shippingaddress', 's_order_details'] as $table) {
        $connection->executeUpdate('DELETE FROM ' . $table . ' WHERE orderID IN (SELECT id FROM s_order WHERE temporaryID = ?)', [$name]);
    }
    $connection->executeUpdate('DELETE FROM s_order WHERE temporaryID = ?', [$name]);
}
$connection->executeUpdate('DELETE FROM s_emarketing_voucher_codes WHERE code = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_emarketing_vouchers WHERE description = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_blog_comments WHERE name = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_blog WHERE title = ?', [FIXTURE_NAME]);
$connection->executeUpdate('DELETE FROM s_statistics_search WHERE searchterm LIKE ?', ['%' . FIXTURE_NAME . '%']);
foreach (array_keys(FIXTURE_CODES) as $hash) {
    $connection->executeUpdate('DELETE FROM s_core_optin WHERE hash = ?', [$hash]);
}
$removeArticles();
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

$connection->insert('s_core_auth_roles', ['name' => FIXTURE_READER, 'description' => '', 'source' => 'custom', 'enabled' => 1, 'admin' => 0]);
$readerRoleId = $connection->lastInsertId();
$connection->executeUpdate(
    "INSERT INTO s_core_acl_roles (roleID, resourceID, privilegeID)
     SELECT ?, resource.id, privilege.id FROM s_core_acl_resources resource
     INNER JOIN s_core_acl_privileges privilege ON privilege.resourceID = resource.id AND privilege.name = 'read'
     WHERE resource.name IN ('mail', 'shipping', 'partner')",
    [$readerRoleId],
);
$connection->executeUpdate(
    "INSERT INTO s_core_acl_roles (roleID, resourceID, privilegeID)
     SELECT ?, resource.id, privilege.id FROM s_core_acl_resources resource
     INNER JOIN s_core_acl_privileges privilege ON privilege.resourceID = resource.id AND privilege.name IN ('create', 'read', 'update')
     WHERE resource.name IN ('blog', 'voucher')",
    [$readerRoleId],
);
$connection->executeUpdate(
    "INSERT INTO s_core_acl_roles (roleID, resourceID, privilegeID)
     SELECT ?, resource.id, privilege.id FROM s_core_acl_resources resource
     INNER JOIN s_core_acl_privileges privilege ON privilege.resourceID = resource.id
     WHERE (resource.name = 'config' AND privilege.name IN ('read', 'update', 'delete')) OR (resource.name = 'article' AND privilege.name IN ('read', 'save'))",
    [$readerRoleId],
);
$readerPassword = bin2hex(random_bytes(16));
$connection->insert('s_core_auth', [
    'roleID' => $readerRoleId, 'username' => FIXTURE_READER, 'password' => password_hash($readerPassword, \PASSWORD_BCRYPT), 'encoder' => 'bcrypt',
    'localeID' => 1, 'name' => FIXTURE_READER, 'email' => 'reader@example.org', 'active' => 1,
    // Shopware 5.6 refuses a login without this date.
    'lockeduntil' => '2020-01-01 00:00:00',
]);
$readerId = $connection->lastInsertId();

$connection->insert('s_core_config_mails', [
    'name' => FIXTURE_NAME, 'frommail' => '', 'fromname' => '', 'subject' => FIXTURE_NAME, 'content' => 'x', 'contentHTML' => '',
    'ishtml' => 0, 'attachment' => '', 'mailtype' => 1, 'context' => serialize(FIXTURE_CONTEXT), 'dirty' => 0,
]);
$mailId = $connection->lastInsertId();
$connection->insert('s_premium_dispatch', ['name' => FIXTURE_NAME, 'description' => '', 'comment' => '', 'active' => 0, 'position' => 99, 'bind_sql' => '1 = 0 /* sw5cs-sql-marker */']);
$dispatchId = $connection->lastInsertId();
$connection->insert('s_cms_support', ['active' => 1, 'name' => FIXTURE_NAME, 'text' => '', 'email' => 'fixture@example.org', 'email_template' => '', 'email_subject' => '', 'text2' => '', 'ticket_typeID' => 0]);
$formId = $connection->lastInsertId();
$connection->insert('s_cms_support_fields', [
    'error_msg' => '', 'name' => 'choice', 'typ' => 'select', 'required' => 1, 'supportID' => $formId, 'label' => '<i>sw5cs-label</i>',
    'class' => 'normal', 'value' => 'One;<b>sw5cs-value</b>', 'added' => $now, 'position' => 1, 'ticket_task' => '',
]);

$connection->insert('s_order_number', ['number' => 500, 'name' => FIXTURE_NAME, '`desc`' => 'Fixture']);
$numberId = $connection->lastInsertId();
$connection->executeUpdate(
    "INSERT INTO s_order (ordernumber, userID, ordertime, status, cleared, paymentID, temporaryID, language, dispatchID, currency, currencyFactor, subshopID)
     SELECT '0', id, ?, -1, 17, 5, ?, '1', 9, 'EUR', 1, 1 FROM s_user WHERE email = 'sw5cs-integration@example.com'",
    [$now, FIXTURE_NAME],
);
$orderId = $connection->lastInsertId();
$connection->executeUpdate(
    "INSERT INTO s_order (ordernumber, userID, ordertime, status, cleared, paymentID, temporaryID, language, dispatchID, currency, currencyFactor, subshopID, invoice_amount, invoice_amount_net)
     SELECT 'sw5cs-document', id, ?, 0, 17, 5, ?, '1', 9, 'EUR', 1, 1, 10, 8.4 FROM s_user WHERE email = 'sw5cs-integration@example.com'",
    [$now, FIXTURE_DOCUMENT],
);
$documentOrderId = $connection->lastInsertId();
$customerId = (int) $connection->fetchColumn('SELECT userID FROM s_order WHERE id = ?', [$documentOrderId]);
foreach (['s_order_billingaddress', 's_order_shippingaddress'] as $table) {
    $connection->insert($table, [
        'userID' => $customerId, 'orderID' => $documentOrderId, 'company' => '', 'salutation' => 'mr', 'firstname' => 'Test', 'lastname' => 'Test',
        'street' => 'Test 1', 'zipcode' => '12345', 'city' => 'Test', 'countryID' => 2,
    ]);
}
$connection->insert('s_order_details', [
    'orderID' => $documentOrderId, 'ordernumber' => 'sw5cs-document', 'articleID' => 0, 'articleordernumber' => 'x', 'price' => 10, 'quantity' => 1,
    'name' => 'Test', 'status' => 0, 'modus' => 0, 'esdarticle' => 0, 'taxID' => 1, 'tax_rate' => 19,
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

echo "fixture_user='" . FIXTURE_NAME . "'\nfixture_key='{$apiKey}'\nfixture_mailing='{$mailingId}'\nfixture_address='" . FIXTURE_ADDRESS . "'\nfixture_emotion_off='{$emotions['off']}'\nfixture_emotion_on='{$emotions['on']}'\n"
    . "fixture_reader='" . FIXTURE_READER . "'\nfixture_reader_password='{$readerPassword}'\nfixture_reader_id='{$readerId}'\nfixture_mail='{$mailId}'\nfixture_dispatch='{$dispatchId}'\nfixture_form='{$formId}'\nfixture_number='{$numberId}'\nfixture_order='{$orderId}'\nfixture_document='{$documentOrderId}'\nfixture_customer='{$customerId}'\n";
