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

namespace Sw5CommunitySecurity\Components\ApiGuard;

use Sw5CommunitySecurity\Components\FieldGuard\RouteName;

/**
 * Backend rights a role needs for REST API resources, in addition to the
 * checks of the core (Shopware\Components\Api\Resource\Resource::checkPrivilege()):
 * the same rights the backend module for the same data uses.
 *
 * Reading countries, shops, customer groups, manufacturers, media and property
 * groups stays free, as before: connectors need this data, it is not personal.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class ApiPrivileges
{
    public const READ = 'read';
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const DELETE = 'delete';

    /**
     * Controller => operation => [ACL resource, privileges of which one is sufficient].
     */
    private const MAP = [
        'addresses' => [
            self::READ => ['customer', ['read', 'detail']],
            self::CREATE => ['customer', ['update']],
            self::UPDATE => ['customer', ['update']],
            self::DELETE => ['customer', ['update']],
        ],
        'caches' => [
            self::READ => ['performance', ['read']],
            self::DELETE => ['performance', ['clear']],
        ],
        'countries' => self::CONFIG,
        'customergroups' => self::CONFIG,
        'shops' => self::CONFIG,
        'generatearticleimages' => [
            self::CREATE => ['article', ['save']],
            self::UPDATE => ['article', ['save']],
        ],
        'manufacturers' => [
            self::CREATE => ['supplier', ['create']],
            self::UPDATE => ['supplier', ['update']],
            self::DELETE => ['supplier', ['delete']],
        ],
        'media' => [
            self::CREATE => ['mediamanager', ['create', 'upload']],
            self::UPDATE => ['mediamanager', ['update']],
            self::DELETE => ['mediamanager', ['delete']],
        ],
        'paymentmethods' => [
            self::READ => ['payment', ['read']],
            self::CREATE => ['payment', ['create']],
            self::UPDATE => ['payment', ['update']],
            self::DELETE => ['payment', ['delete']],
        ],
        'propertygroups' => [
            self::CREATE => ['article', ['save']],
            self::UPDATE => ['article', ['save']],
            self::DELETE => ['article', ['delete']],
        ],
        'variants' => [
            self::READ => ['article', ['read']],
            self::CREATE => ['article', ['save']],
            self::UPDATE => ['article', ['save']],
            self::DELETE => ['article', ['delete']],
        ],
    ];

    private const CONFIG = [
        self::CREATE => ['config', ['create']],
        self::UPDATE => ['config', ['update']],
        self::DELETE => ['config', ['delete']],
    ];

    /**
     * Type of a translation (lower case) => [ACL resource, privileges for
     * reading, privileges for writing]. Every other type belongs to the
     * settings of the shop.
     */
    private const TRANSLATIONS = [
        'article' => self::ARTICLE_TRANSLATION,
        'variant' => self::ARTICLE_TRANSLATION,
        'link' => self::ARTICLE_TRANSLATION,
        'download' => self::ARTICLE_TRANSLATION,
        'articleimage' => self::ARTICLE_TRANSLATION,
        'configuratorgroup' => self::ARTICLE_TRANSLATION,
        'configuratoroption' => self::ARTICLE_TRANSLATION,
        'propertygroup' => self::ARTICLE_TRANSLATION,
        'propertyoption' => self::ARTICLE_TRANSLATION,
        'propertyvalue' => self::ARTICLE_TRANSLATION,
        'supplier' => ['supplier', ['read'], ['update']],
        'category' => ['category', ['read'], ['update']],
        'emotion' => ['emotion', ['read'], ['update']],
        'emotionelement' => ['emotion', ['read'], ['update']],
        'blog' => ['blog', ['read'], ['update']],
        'forms' => ['form', ['read'], ['createupdate']],
        'page' => ['site', ['read'], ['updateSite']],
        'config_payment' => ['payment', ['read'], ['update']],
        'config_dispatch' => ['shipping', ['read'], ['update']],
        'config_mails' => ['mail', ['read'], ['update']],
    ];

    /**
     * Content types of the shop: controller "Custom<Name>", with the rights
     * of the backend module of the same name (ContentTypeBundle/Controller/Backend/ContentType.php).
     */
    private const CONTENT_TYPE_PREFIX = 'custom';
    private const NO_CONTENT_TYPES = ['customers', 'customergroups', 'customerstreams'];
    private const CONTENT_TYPE_PRIVILEGES = [
        self::READ => ['read'],
        self::CREATE => ['create'],
        self::UPDATE => ['edit'],
        self::DELETE => ['delete'],
    ];

    private const ARTICLE_TRANSLATION = ['article', ['read'], ['save']];

    private const OTHER_TRANSLATION = ['config', ['read'], ['update']];

    /**
     * Rights needed for a request; all of them must be granted.
     *
     * @param string       $action       action name as set by the API router (index, get, post, put, delete, batch, batchDelete)
     * @param list<string> $translations types of the translations in the request (translations only)
     *
     * @return list<array{string, list<string>}> [ACL resource, privileges of which one is sufficient]
     */
    public static function required(string $controller, string $action, array $translations = []): array
    {
        $controller = RouteName::normalize($controller);
        $operations = self::operations($action);

        if ($controller === 'translations') {
            $required = [];
            // Without a type, translations of all types are concerned.
            foreach ($translations === [] ? [''] : $translations as $type) {
                $rights = self::TRANSLATIONS[strtolower($type)] ?? self::OTHER_TRANSLATION;
                $required[$rights[0]] = [$rights[0], $operations === [self::READ] ? $rights[1] : $rights[2]];
            }

            return $operations === [] ? [] : array_values($required);
        }

        $isContentType = strncmp($controller, self::CONTENT_TYPE_PREFIX, \strlen(self::CONTENT_TYPE_PREFIX)) === 0
            && !\in_array($controller, self::NO_CONTENT_TYPES, true);

        $required = [];
        foreach ($operations as $operation) {
            if ($isContentType) {
                $required[] = [$controller, self::CONTENT_TYPE_PRIVILEGES[$operation]];
            } elseif (isset(self::MAP[$controller][$operation])) {
                $required[] = self::MAP[$controller][$operation];
            }
        }

        return $required;
    }

    /**
     * @return list<self::READ|self::CREATE|self::UPDATE|self::DELETE>
     */
    private static function operations(string $action): array
    {
        $action = RouteName::normalize($action);

        switch (true) {
            case strncmp($action, 'batchdelete', 11) === 0:
                return [self::DELETE];
            case strncmp($action, 'batch', 5) === 0:
                // Each entry creates or updates a record.
                return [self::CREATE, self::UPDATE];
            case strncmp($action, 'index', 5) === 0:
            case strncmp($action, 'get', 3) === 0:
                return [self::READ];
            case strncmp($action, 'post', 4) === 0:
                return [self::CREATE];
            case strncmp($action, 'put', 3) === 0:
                return [self::UPDATE];
            case strncmp($action, 'delete', 6) === 0:
                return [self::DELETE];
            default:
                return [];
        }
    }
}
