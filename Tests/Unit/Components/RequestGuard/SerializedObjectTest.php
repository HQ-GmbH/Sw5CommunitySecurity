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

use ArrayObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use Sw5CommunitySecurity\Components\RequestGuard\SerializedObject;

/**
 * Only harmless objects (stdClass, ArrayObject) are used.
 */
final class SerializedObjectTest extends TestCase
{
    /**
     * @dataProvider objects
     */
    public function testObjectsAreRecognised(string $value): void
    {
        static::assertTrue(SerializedObject::isContainedIn($value));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function objects(): array
    {
        return [
            'object' => [serialize(new stdClass())],
            'object with properties' => [serialize((object) ['a' => 1, 'b' => 'text'])],
            'internal class' => [serialize(new ArrayObject([1, 2]))],
            'own format' => ['C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}'],
            'enum' => ['E:11:"Marker:Case";'],
            'first entry of a list' => [serialize([new stdClass()])],
            'later entry of a list' => [serialize(['a' => 'text', 'b' => new stdClass()])],
            'nested list' => [serialize([[1], [[new stdClass()]]])],
            'leading white space' => ["\n " . serialize(new stdClass())],
            'plus sign in the length' => ['O:+8:"stdClass":0:{}'],
        ];
    }

    /**
     * @dataProvider ordinaryValues
     */
    public function testOrdinaryValuesAreKept(string $value): void
    {
        static::assertFalse(SerializedObject::isContainedIn($value));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ordinaryValues(): array
    {
        return [
            'empty' => [''],
            'one character' => ['O'],
            'text' => ['Hallo, ich habe eine Frage: Wann kommt die Ware?'],
            'text that mentions the format' => ['Mein Plugin meldet O:8:"stdClass":0:{} im Protokoll.'],
            'size' => ['O: 12 mm, C: 8 mm'],
            'size without spaces' => ['O:12,C:8'],
            'time' => ['12:30:45'],
            'json' => ['{"O":{"8":"stdClass"}}'],
            'list as json' => ['[{"a":1}]'],
            'address' => ['https://www.example.com/?a=1'],
            'drive' => ['C:\\Daten\\Bild.jpg'],
            'serialized list' => [serialize(['a' => 1, 'b' => ['c' => 'text', 'd' => null]])],
            'serialized text' => [serialize('O:8:"stdClass":0:{}')],
            'serialized number' => [serialize(5)],
        ];
    }
}
