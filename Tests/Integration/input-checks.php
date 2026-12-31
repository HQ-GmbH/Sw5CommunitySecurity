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
 * Checks in a booted shop: names stored through Doctrine, the input of the
 * captcha method "legacy" and the library of the input filter. Writes nothing.
 *
 * Usage: php Tests/Integration/input-checks.php <shopware-root>
 */

use Shopware\Models\Article\Esd;
use Shopware\Models\Payment\Payment;
use Sw5CommunitySecurity\Components\FieldGuard\InvalidNameException;
use Sw5CommunitySecurity\Components\RequestGuard\FilterLibrary;
use Sw5CommunitySecurity\Subscriber\RequestGuardSubscriber;

if ($argc !== 2 || !is_file($argv[1] . '/autoload.php')) {
    fwrite(STDERR, "Usage: php input-checks.php <shopware-root>\n");
    exit(2);
}

$shopwareRoot = realpath($argv[1]);
chdir($shopwareRoot);
require $shopwareRoot . '/autoload.php';

$kernel = new Shopware\Kernel('production', false);
$kernel->boot();
$container = $kernel->getContainer();
$models = $container->get('models');

// Before any output, because registering the shop starts the session.
$shop = $models->getRepository(Shopware\Models\Shop\Shop::class)->getActiveDefault();
if ($container->has('shopware.components.shop_registration_service')) {
    $container->get('shopware.components.shop_registration_service')->registerShop($shop);
} else {
    $shop->registerResources();
}

function check(bool $passed, string $label): void
{
    if (!$passed) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
    echo '  ok: ' . $label . PHP_EOL;
}

function isRejected($models, $entity): bool
{
    try {
        $models->persist($entity);
    } catch (InvalidNameException $exception) {
        return true;
    } finally {
        $models->clear();
    }

    return false;
}

foreach (['s_plugin_sw5cs' => false, '' => false, 's_plugin sw5cs' => true] as $table => $rejected) {
    $payment = new Payment();
    $payment->fromArray(['name' => 'sw5cs', 'Table' => $table]);
    check(isRejected($models, $payment) === $rejected, 'payment method with table "' . $table . '" is ' . ($rejected ? 'rejected' : 'accepted'));
}
foreach (['sw5cs.pdf' => false, 'folder/sw5cs.pdf' => false, '../sw5cs.pdf' => true] as $file => $rejected) {
    $esd = new Esd();
    $esd->setFile($file);
    check(isRejected($models, $esd) === $rejected, 'download file "' . $file . '" is ' . ($rejected ? 'rejected' : 'accepted'));
}

$subscriber = $container->get(RequestGuardSubscriber::class);
$request = static function (array $params): Enlight_Controller_Request_RequestHttp {
    $request = new Enlight_Controller_Request_RequestHttp();
    $request->setModuleName('frontend')->setControllerName('forms')->setActionName('index');
    foreach ($params as $name => $value) {
        $request->setPost($name, $value);
    }

    return $request;
};

$captcha = $container->get('shopware.captcha.legacy_captcha');
$solution = substr(md5('sw5cs'), 0, 5);
foreach ([
    'missing input' => [['sRand' => 'sw5cs'], false],
    'empty input' => [['sRand' => 'sw5cs', 'sCaptcha' => ''], false],
    'part of the solution' => [['sRand' => 'sw5cs', 'sCaptcha' => $solution[0]], false],
    'solution' => [['sRand' => 'sw5cs', 'sCaptcha' => strtoupper($solution)], true],
] as $label => [$params, $valid]) {
    $form = $request($params);
    $subscriber->onRouteShutdown(new Enlight_Controller_EventArgs(['request' => $form]));
    check($captcha->validate($form) === $valid, 'captcha: ' . $label . ($valid ? ' is accepted' : ' is not accepted'));
}

$subscriber->beforeInputFilter(new Enlight_Controller_EventArgs(['request' => $request([])]));
if (!class_exists(voku\helper\AntiXSS::class)) {
    echo '  skipped: this Shopware version does not use the library of the input filter', PHP_EOL;
    exit(0);
}

$file = (string) (new ReflectionClass(voku\helper\AntiXSS::class))->getFileName();
check(strpos($file, 'Lib/anti-xss/AntiXSS.php') !== false, 'input filter uses version ' . FilterLibrary::VERSION . ' of its library');

require_once $shopwareRoot . '/engine/Shopware/Plugins/Default/Frontend/InputFilter/Bootstrap.php';
$filter = static fn (string $value) => Shopware_Plugins_Frontend_InputFilter_Bootstrap::filterValue($value, '#sw5cs-never#', false);
foreach (['Größe 5 < 10 & "x"', 'P@ss/w0rd!$%&=?', 'https://example.org/?a=1&b=2'] as $value) {
    check($filter($value) === $value, 'input filter keeps ordinary text');
}
$start = microtime(true);
$filter(str_repeat('<a', 1000) . "'>" . str_repeat("'", 26));
check(microtime(true) - $start < 1.0, 'input filter handles nested text quickly');
