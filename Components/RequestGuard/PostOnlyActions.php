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

namespace Sw5CommunitySecurity\Components\RequestGuard;

/**
 * Storefront actions that change state (notepad, product comparison) and
 * therefore must only be called with POST (shopware5/shopware issue #2603).
 *
 * Shopware 5.7.20 does not check the request method in these actions
 * (engine/Shopware/Controllers/Frontend/Note.php: addAction, ajaxAddAction,
 * deleteAction; Compare.php: addArticleAction, deleteArticleAction,
 * deleteAllAction). Other sites could therefore change a visitor's notepad or
 * comparison with a plain link or image. The Bare theme already sends all of
 * them as POST forms (themes/Frontend/Bare/frontend/detail/actions.tpl,
 * listing/product-box/product-actions.tpl, compare/index.tpl,
 * note/item.tpl) and Shopware validates the CSRF token of POST requests.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class PostOnlyActions
{
    /**
     * Names are compared in the form Shopware's dispatcher resolves them to:
     * DispatchFormatHelper::formatNameForDispatch() drops every character
     * other than letters and digits, and PHP resolves class and method names
     * without case. So "add_article", "addArticle" and any other spelling
     * that differs only in other characters or in case reach the same action.
     */
    private const ACTIONS = [
        'note' => ['add', 'ajaxadd', 'delete'],
        'compare' => ['addarticle', 'deletearticle', 'deleteall'],
    ];

    public static function requiresPost(string $controller, string $action): bool
    {
        $actions = self::ACTIONS[self::normalise($controller)] ?? null;

        return $actions !== null && \in_array(self::normalise($action), $actions, true);
    }

    private static function normalise(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }
}
