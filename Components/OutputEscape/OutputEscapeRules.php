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

namespace Sw5CommunitySecurity\Components\OutputEscape;

/**
 * Encodes texts of customers and authors where a template outputs them
 * without a modifier that does so.
 *
 * Works on the code Smarty 3.1.12 compiles, so it also covers changed
 * templates of other themes. Only the variables listed here are concerned;
 * they contain plain text. A template that already encodes the value compiles
 * to other code and stays unchanged. Entities in the value are kept
 * (double_encode = false), so an encoded value is shown as before.
 *
 * The generated code is plain PHP without any reference to this plugin, so
 * compiled templates keep working after the plugin was removed.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class OutputEscapeRules
{
    /**
     * One index of an array in compiled code: a literal or a variable.
     */
    private const INDEX = '\[(?:\'[^\'\]]*\'|\d+|\$_smarty_tpl->tpl_vars\[\'\w+\'\]->value)\]';

    private const ADDRESS = '\[\'(?:company|department|title|firstname|lastname|street|zipcode|city|phone|ustid|additional_address_line1|additional_address_line2|additionalAddressLine1|additionalAddressLine2)\'\]';

    /**
     * Variable => index pattern of its texts.
     */
    private const TEXTS = [
        // Documents (documents/*.tpl)
        'User' => self::INDEX . self::ADDRESS,
        'Order' => '\[\'_order\'\]\[\'customercomment\'\]',
        // Customer account
        'sUserData' => '(?:\[\'additional\'\]\[\'user\'\]\[\'(?:title|firstname|lastname|email)\'\]|\[\'(?:billingaddress|shippingaddress)\'\]' . self::ADDRESS . ')',
        'userInfo' => '\[\'(?:title|firstname|lastname|email|company)\'\]',
        'offerPosition' => '\[\'customercomment\'\]',
        'form_data' => '(?:\[\'(?:email|profile|password)\'\]\[\'\w+\'\]|(?:\[\'profile\'\])?\[\'birthday\'\](?:\[\'\w+\'\])?)',
        'extraData' => '\[\'\w+\'\]',
        // Reviews and comments
        'vote' => '\[\'(?:name|headline|comment|email)\'\]',
        // Blog
        'sArticle' => '\[\'author\'\]\[\'name\'\]',
        'author' => '\[\'name\'\]',
        'tag' => '\[\'name\'\]',
    ];

    /**
     * Part of the template path => variables of these templates only, because
     * their names are too general to be used for other templates.
     */
    private const TEXTS_OF_TEMPLATES = [
        'backend/search/' => [
            'item' => '\[\'(?:name|description|number|company|firstname|lastname|street|zipcode|city|shopName|dispatchName|paymentName|orderStateName)\'\]',
        ],
        'frontend/listing/filter/' => [
            'startMin' => '',
            'startMax' => '',
            'rangeMin' => '',
            'rangeMax' => '',
            'value' => '',
        ],
        'frontend/address/' => ['key' => '', 'val' => ''],
        'component_manufacturer_slider' => ['supplier' => '\[\'name\'\]'],
    ];

    /**
     * Names that may contain markup where they are shown as content, but not
     * in the attributes "title" and "aria-label".
     */
    private const ATTRIBUTE_TEXTS = [
        'sDispatch' => '\[\'name\'\]',
        'offerPosition' => '\[\'dispatch\'\]\[\'name\'\]',
        'sCategory' => '\[\'(?:name|description)\'\]',
        'option' => '\[\'optionname\'\]',
        'relatedProductStream' => '\[\'name\'\]',
        'sBasketItem' => '\[\'articlename\'\]',
    ];

    /**
     * Modifier strip_tags in compiled code: preg_replace('!<[^>]*?>!', ' ', ...).
     */
    private const STRIP_TAGS = 'preg_replace\(\'!<\[\^>\]\*\?>!\',\s*\' \',\s*';

    /**
     * Functions that keep markup in the value; it is encoded before them.
     */
    private const INNER_FUNCTIONS = 'nl2br|smarty_modifier_replace|smarty_mb_wordwrap|wordwrap';

    private const TRUNCATE = 'smarty_modifier_truncate';

    /**
     * Further argument of a modifier: a string or a plain word or number.
     */
    private const ARGUMENT = ',\s*(?:"[^"$]*"|\'[^\']*\'|[\w.\-]+)';

    /**
     * @param string $templatePath path of the template file, for rules of single templates
     */
    public static function apply(string $compiledCode, string $templatePath = ''): string
    {
        $texts = self::TEXTS;
        $path = str_replace('\\', '/', $templatePath);
        foreach (self::TEXTS_OF_TEMPLATES as $part => $textsOfTemplates) {
            if (strpos($path, $part) !== false) {
                $texts += $textsOfTemplates;
            }
        }

        foreach ($texts as $variable => $index) {
            $start = '$_smarty_tpl->tpl_vars[\'' . $variable . '\']->value';
            if (strpos($compiledCode, $start) === false) {
                continue;
            }

            $value = preg_quote($start, '~') . $index;
            $compiledCode = self::replace(
                '~(<\?php echo )(' . $value . '|' . self::TRUNCATE . '\(' . $value . '(?:' . self::ARGUMENT . ')*\))(\s*;\s*\?>)~',
                $compiledCode,
            );
            $compiledCode = self::replace(
                '~(<\?php echo (?:(?:' . self::INNER_FUNCTIONS . ')\()+)(' . $value . ')((?:' . self::ARGUMENT . '|\))+;\s*\?>)~',
                $compiledCode,
            );
        }

        foreach (self::ATTRIBUTE_TEXTS as $variable => $index) {
            $value = preg_quote('$_smarty_tpl->tpl_vars[\'' . $variable . '\']->value', '~') . $index;
            $compiledCode = self::replace(
                '~(\b(?:title|aria-label)="<\?php echo )(' . $value . '|' . self::STRIP_TAGS . $value . '\))(\s*;\s*\?>)~',
                $compiledCode,
            );
        }

        return $compiledCode;
    }

    private static function replace(string $pattern, string $code): string
    {
        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $match): string => ($match[1] ?? '') . 'htmlspecialchars((string) ' . ($match[2] ?? '') . ', ENT_QUOTES, \'UTF-8\', false)' . ($match[3] ?? ''),
            $code,
        );

        return $replaced ?? $code;
    }
}
