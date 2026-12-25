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

namespace Sw5CommunitySecurity\Tests\Unit\Components\ApiGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\ApiGuard\ApiPrivileges;

final class ApiPrivilegesTest extends TestCase
{
    /**
     * @dataProvider provideRequests
     *
     * @param list<string>                      $translations
     * @param list<array{string, list<string>}> $expected
     */
    public function testRequiredRights(string $controller, string $action, array $translations, array $expected): void
    {
        static::assertSame($expected, ApiPrivileges::required($controller, $action, $translations));
    }

    /**
     * @return iterable<string, array{string, string, list<string>, list<array{string, list<string>}>}>
     */
    public static function provideRequests(): iterable
    {
        yield 'read addresses' => ['addresses', 'index', [], [['customer', ['read', 'detail']]]];
        yield 'one address' => ['Addresses', 'get', [], [['customer', ['read', 'detail']]]];
        yield 'other spelling' => ['add-resses', 'delete', [], [['customer', ['update']]]];
        yield 'payment methods' => ['paymentMethods', 'index', [], [['payment', ['read']]]];
        yield 'read shops stays free' => ['shops', 'index', [], []];
        yield 'change shops' => ['shops', 'put', [], [['config', ['update']]]];
        yield 'batch' => ['media', 'batch', [], [['mediamanager', ['create', 'upload']], ['mediamanager', ['update']]]];
        yield 'batch delete' => ['manufacturers', 'batchDelete', [], [['supplier', ['delete']]]];
        yield 'variants' => ['variants', 'post', [], [['article', ['save']]]];
        yield 'checked by the core' => ['articles', 'put', [], []];
        yield 'product translation' => ['translations', 'post', ['article'], [['article', ['save']]]];
        yield 'several translations' => ['translations', 'batch', ['article', 'variant', 'category'], [['article', ['save']], ['category', ['update']]]];
        yield 'settings translation' => ['translations', 'put', ['config_units'], [['config', ['update']]]];
        yield 'translation without type' => ['translations', 'index', [], [['config', ['read']]]];
        yield 'content type' => ['CustomStore', 'put', [], [['customstore', ['edit']]]];
        yield 'customers are no content type' => ['customers', 'put', [], []];
        yield 'unknown action' => ['addresses', 'invalid', [], []];
    }
}
