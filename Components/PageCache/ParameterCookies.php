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

namespace Sw5CommunitySecurity\Components\PageCache;

/**
 * Cookies named like storefront request parameters; the module removes them
 * from the request before routing goes on, so that only the address of a page
 * decides its content in the page cache.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ParameterCookies
{
    /**
     * Set by Shopware itself while it builds the cache headers; never taken from a request.
     */
    public const INTERNAL_PARAMETER = '__cache';

    private const NAMES = [
        self::INTERNAL_PARAMETER,
        // parameters of the core storefront controllers
        'action', 'callback', 'categoryFilter', 'categoryId', 'controller', 'first_name_confirmation', 'fromDate',
        'group', 'limit', 'loadFacets', 'max', 'min', 'name', 'offset', 'ordernumber', 'productBoxLayout', 'sAddAccessories',
        'sArticle', 'sCaptcha', 'sCategory', 'sConfirmation', 'sCustom', 'sDelete', 'sDetails', 'sID', 'sInquiry',
        'sPage', 'sRand', 'sSort', 'sSupplier', 'sUnsubscribe', 'sVoteName', 'sidebar', 'toDate', 'type',
        // listing, search and blog parameters
        'articleId', 'blogArticle', 'category', 'eMail', 'emotionId', 'fixedImageSize', 'hideCurrency',
        'immediateDelivery', 'isXHR', 'loadProducts', 'maxHeight', 'maxLength', 'maxWeight', 'maxWidth', 'minHeight',
        'minLength', 'minWeight', 'minWidth', 'number', 'numbers', 'pageId', 'pages', 'perPage', 'priceMax', 'priceMin',
        'rating', 'sAtom', 'sController', 'sFilterAuthor', 'sFilterDate', 'sFilterGroup', 'sFilterProperties',
        'sFilterTags', 'sPerPage', 'sRss', 'sSearch', 'sTarget', 'sTargetAction', 'sTemplate', 'sVoteMail', 'secret',
        'shippingFree', 'sort', 'start', 'streamId', 'template', 'themeHash', 'variants',
    ];

    /**
     * @param iterable<array-key, mixed> $cookieNames names of the cookies of the request
     *
     * @return list<string> the names to remove
     */
    public static function toRemove(iterable $cookieNames): array
    {
        $names = array_flip(self::NAMES);
        $remove = [];
        foreach ($cookieNames as $name) {
            if (\is_string($name) && isset($names[$name])) {
                $remove[] = $name;
            }
        }

        return $remove;
    }
}
