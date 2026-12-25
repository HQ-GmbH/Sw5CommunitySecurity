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

namespace Sw5CommunitySecurity\Tests\Unit\Components\OutputEscape;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\OutputEscape\OutputEscapeRules;

final class OutputEscapeRulesTest extends TestCase
{
    private const VALUE = '$_smarty_tpl->tpl_vars[\'%s\']->value%s';

    public function testPlainOutputIsEncoded(): void
    {
        foreach ([
            ['User', "['billing']['company']"],
            ['Order', "['_order']['customercomment']"],
            ['vote', "['headline']"],
            ['sUserData', "['additional']['user']['firstname']"],
        ] as [$variable, $index]) {
            $value = \sprintf(self::VALUE, $variable, $index);
            static::assertSame(
                '<p><?php echo ' . self::encoded($value) . ';?></p>',
                OutputEscapeRules::apply('<p><?php echo ' . $value . ';?></p>'),
            );
        }
    }

    public function testTheValueIsEncodedBeforeFunctionsWithMarkup(): void
    {
        $value = \sprintf(self::VALUE, 'vote', "['comment']");

        static::assertSame(
            '<?php echo nl2br(' . self::encoded($value) . ');?>',
            OutputEscapeRules::apply('<?php echo nl2br(' . $value . ');?>'),
        );
        static::assertSame(
            '<?php echo nl2br(smarty_modifier_replace(' . self::encoded($value) . ',"a",\'b\'));?>',
            OutputEscapeRules::apply('<?php echo nl2br(smarty_modifier_replace(' . $value . ',"a",\'b\'));?>'),
        );
        static::assertSame(
            '<?php echo ' . self::encoded('smarty_modifier_truncate(' . $value . ',60)') . ';?>',
            OutputEscapeRules::apply('<?php echo smarty_modifier_truncate(' . $value . ',60);?>'),
        );
    }

    public function testOtherOutputStaysUnchanged(): void
    {
        foreach ([
            '<?php echo htmlspecialchars(' . \sprintf(self::VALUE, 'vote', "['comment']") . ', ENT_QUOTES);?>',
            '<?php echo ' . \sprintf(self::VALUE, 'vote', "['points']") . ';?>',
            '<?php echo ' . \sprintf(self::VALUE, 'article', "['name']") . ';?>',
            '<?php if (' . \sprintf(self::VALUE, 'vote', "['comment']") . '){?>',
        ] as $code) {
            static::assertSame($code, OutputEscapeRules::apply($code));
        }
        $once = OutputEscapeRules::apply('<?php echo ' . \sprintf(self::VALUE, 'vote', "['comment']") . ';?>');
        static::assertSame($once, OutputEscapeRules::apply($once));
    }

    public function testBackendSearchOnly(): void
    {
        $value = \sprintf(self::VALUE, 'item', "['firstname']");
        $code = '<?php echo ' . $value . ';?>';

        static::assertSame($code, OutputEscapeRules::apply($code, '/themes/x/item.tpl'));
        static::assertSame('<?php echo ' . self::encoded($value) . ';?>', OutputEscapeRules::apply($code, '/themes/Backend/ExtJs/backend/search/customers.tpl'));
    }

    public function testValuesOfFilterAndAddressTemplatesOnly(): void
    {
        foreach ([
            ['startMin', '/themes/Frontend/Bare/frontend/listing/filter/facet-range.tpl'],
            ['value', '/themes/Frontend/Own/frontend/listing/filter/facet-date.tpl'],
            ['key', '/themes/Frontend/Bare/frontend/address/ajax_editor.tpl'],
            ['val', '\\themes\\Frontend\\Bare\\frontend\\address\\ajax_selection.tpl'],
        ] as [$variable, $path]) {
            $value = \sprintf(self::VALUE, $variable, '');
            $code = 'value="<?php echo ' . $value . ';?>"';

            static::assertSame($code, OutputEscapeRules::apply($code, '/themes/Frontend/Bare/frontend/index/index.tpl'));
            static::assertSame('value="<?php echo ' . self::encoded($value) . ';?>"', OutputEscapeRules::apply($code, $path));
        }
        // Methods of an object are other code.
        $code = '<?php echo ' . \sprintf(self::VALUE, 'value', '->getId()') . ';?>';
        static::assertSame($code, OutputEscapeRules::apply($code, '/frontend/listing/filter/facet-rating.tpl'));
    }

    public function testManufacturerSliderOnly(): void
    {
        $value = \sprintf(self::VALUE, 'supplier', "['name']");
        $code = '<?php echo ' . $value . ';?>';

        static::assertSame($code, OutputEscapeRules::apply($code, '/themes/Frontend/Bare/frontend/index/index.tpl'));
        static::assertSame('<?php echo ' . self::encoded($value) . ';?>', OutputEscapeRules::apply($code, '/themes/Frontend/Bare/widgets/emotion/components/component_manufacturer_slider.tpl'));
    }

    public function testFormValuesAreEncoded(): void
    {
        foreach ([['form_data', "['birthday']"], ['form_data', "['profile']['birthday']['year']"], ['extraData', "['sessionKey']"]] as [$variable, $index]) {
            $value = \sprintf(self::VALUE, $variable, $index);
            static::assertSame('<?php echo ' . self::encoded($value) . ';?>', OutputEscapeRules::apply('<?php echo ' . $value . ';?>'));
        }
    }

    public function testNamesAreEncodedInAttributesOnly(): void
    {
        $value = \sprintf(self::VALUE, 'relatedProductStream', "['name']");
        static::assertSame(
            '<a title="<?php echo ' . self::encoded($value) . ';?>"><?php echo ' . $value . ';?></a>',
            OutputEscapeRules::apply('<a title="<?php echo ' . $value . ';?>"><?php echo ' . $value . ';?></a>'),
        );

        $value = 'preg_replace(\'!<[^>]*?>!\', \' \', ' . \sprintf(self::VALUE, 'sBasketItem', "['articlename']") . ')';
        static::assertSame(
            'title="<?php echo ' . self::encoded($value) . ';?>"',
            OutputEscapeRules::apply('title="<?php echo ' . $value . ';?>"'),
        );
    }

    private static function encoded(string $value): string
    {
        return 'htmlspecialchars((string) ' . $value . ', ENT_QUOTES, \'UTF-8\', false)';
    }
}
