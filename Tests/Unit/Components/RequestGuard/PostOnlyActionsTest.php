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

namespace Sw5CommunitySecurity\Tests\Unit\Components\RequestGuard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\RequestGuard\PostOnlyActions;

final class PostOnlyActionsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function actions(): iterable
    {
        yield 'note add' => ['note', 'add', true];
        yield 'note ajax add, method form' => ['note', 'ajaxAdd', true];
        yield 'note ajax add, URL form' => ['note', 'ajax_add', true];
        yield 'note delete' => ['note', 'delete', true];
        yield 'compare add, URL form' => ['compare', 'add_article', true];
        yield 'compare add, method form' => ['compare', 'addArticle', true];
        yield 'compare delete' => ['compare', 'delete_article', true];
        yield 'compare delete all' => ['compare', 'deleteAll', true];
        yield 'case is ignored' => ['Note', 'ADD', true];
        yield 'dash is ignored' => ['compare', 'add-article', true];
        yield 'dot is ignored like in the dispatcher' => ['compare', 'add.article', true];
        yield 'space is ignored like in the dispatcher' => ['compare', 'delete all', true];
        yield 'other characters are ignored like in the dispatcher' => ['note', 'ajax!add', true];
        yield 'characters inside a word are ignored' => ['note', 'a.dd', true];
        yield 'controller name, other characters ignored' => ['no.te', 'add', true];
        yield 'controller name, case ignored' => ['COMPARE', 'delete_article', true];
        yield 'digits are kept' => ['note', 'add2', false];
        yield 'note list only reads' => ['note', 'index', false];
        yield 'compare overlay only reads' => ['compare', 'overlay', false];
        yield 'compare list only reads' => ['compare', 'get_list', false];
        yield 'other controller, same action name' => ['checkout', 'add', false];
        yield 'empty names' => ['', '', false];
    }

    #[DataProvider('actions')]
    public function testRequiresPost(string $controller, string $action, bool $expected): void
    {
        static::assertSame($expected, PostOnlyActions::requiresPost($controller, $action));
    }
}
