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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\FieldGuard\StoredNames;

#[CoversClass(StoredNames::class)]
final class StoredNamesTest extends TestCase
{
    #[DataProvider('tables')]
    public function testTable(string $name, bool $valid): void
    {
        static::assertSame($valid, StoredNames::isTable($name));
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function tables(): iterable
    {
        yield ['s_plugin_payment', true];
        yield ['shop.s_plugin_payment', true];
        yield ['', false];
        yield ['s_plugin payment', false];
        yield ['s_plugin,payment', false];
        yield ["s_plugin\n", false];
        yield ['a.b.c', false];
    }

    #[DataProvider('files')]
    public function testFile(string $name, bool $valid): void
    {
        static::assertSame($valid, StoredNames::isRelativeFile($name));
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function files(): iterable
    {
        yield ['', true];
        yield ['Handbuch 1.0..pdf', true];
        yield ['ordner/handbuch.zip', true];
        yield ['../handbuch.zip', false];
        yield ['ordner\\..\\handbuch.zip', false];
        yield ['/handbuch.zip', false];
        yield ["hand\0buch.zip", false];
    }

    public function testContentTypeNames(): void
    {
        static::assertTrue(StoredNames::hasValidContentTypeNames([]));
        static::assertTrue(StoredNames::hasValidContentTypeNames(['internalName' => '', 'fields' => 'x']));
        static::assertTrue(StoredNames::hasValidContentTypeNames(['name' => 'Neue Rezepte!', 'internalName' => 'neue_Rezepte2', 'fields' => [['name' => 'titel', 'label' => 'Titel: x'], 'x']]));
        static::assertFalse(StoredNames::hasValidContentTypeNames(['internalName' => 'neue rezepte']));
        static::assertFalse(StoredNames::hasValidContentTypeNames(['internalName' => ['x']]));
        static::assertFalse(StoredNames::hasValidContentTypeNames(['internalName' => 'rezepte', 'fields' => [['name' => 'titel'], ['name' => 'titel(1)']]]));
        static::assertFalse(StoredNames::hasValidContentTypeNames(['internalName' => str_repeat('a', 65)]));
    }
}
