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

namespace Sw5CommunitySecurity\Tests\Unit\Components\FieldGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\FieldGuard\SecretConfigMasker;

/**
 * Only harmless markers are used; nothing here is a real secret.
 */
final class SecretConfigMaskerTest extends TestCase
{
    public function testPasswordTypeIsSecret(): void
    {
        static::assertTrue(SecretConfigMasker::isSecret(['type' => 'password', 'name' => 'anything']));
    }

    public function testSecretWordInNameIsSecret(): void
    {
        static::assertTrue(SecretConfigMasker::isSecret(['type' => 'text', 'name' => 'mailer_password']));
        static::assertTrue(SecretConfigMasker::isSecret(['type' => 'text', 'name' => 'api_key']));
        static::assertTrue(SecretConfigMasker::isSecret(['type' => 'text', 'name' => 'clientSecret']));
    }

    public function testCheckboxWithPasswordInNameIsNotSecret(): void
    {
        static::assertFalse(SecretConfigMasker::isSecret(['type' => 'boolean', 'name' => 'accountPasswordCheck']));
        static::assertFalse(SecretConfigMasker::isSecret(['type' => 'checkbox', 'name' => 'doublepasswordvalidation']));
    }

    public function testPlainTextElementIsNotSecret(): void
    {
        static::assertFalse(SecretConfigMasker::isSecret(['type' => 'text', 'name' => 'shopName']));
    }

    public function testMaskBlanksSecretValuesOnly(): void
    {
        $form = [
            'elements' => [
                [
                    'name' => 'mailer_password',
                    'type' => 'text',
                    'value' => 'marker-secret',
                    'values' => [['shopId' => 1, 'value' => 'marker-secret']],
                ],
                [
                    'name' => 'shopName',
                    'type' => 'text',
                    'value' => 'Demo',
                    'values' => [['shopId' => 1, 'value' => 'Demo']],
                ],
            ],
        ];

        [$masked, $names] = (new SecretConfigMasker())->mask($form);

        $expected = $form;
        $expected['elements'][0]['value'] = null;
        $expected['elements'][0]['values'][0]['value'] = null;

        static::assertSame(['mailer_password'], $names);
        static::assertSame($expected, $masked);
    }

    public function testMaskWithoutElementsReturnsInput(): void
    {
        [$masked, $names] = (new SecretConfigMasker())->mask(['label' => 'x']);

        static::assertSame(['label' => 'x'], $masked);
        static::assertSame([], $names);
    }
}
