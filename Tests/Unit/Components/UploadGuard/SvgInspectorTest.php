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

namespace Sw5CommunitySecurity\Tests\Unit\Components\UploadGuard;

use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\UploadGuard\SvgInspector;

final class SvgInspectorTest extends TestCase
{
    private const NAMESPACES = 'xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"';

    /**
     * @dataProvider provideHarmless
     */
    public function testHarmlessImages(string $svg): void
    {
        static::assertFalse(SvgInspector::isActive($svg));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHarmless(): iterable
    {
        yield 'plain' => [self::svg('<path d="M0 0"/><style>.a{fill:red}</style>')];
        yield 'reference' => [self::svg('<use xlink:href="#a"/><a href="https://example.org/">x</a>')];
        yield 'embedded image' => [self::svg('<image xlink:href="data:image/png;base64,iVBORw0KGgo="/>')];
        yield 'animation' => [self::svg('<animate attributeName="opacity" values="0;1"/>')];
        yield 'namespace entity' => ['<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [<!ENTITY ns_ai "http://ns.adobe.com/AdobeIllustrator/10.0/">]><svg xmlns="http://www.w3.org/2000/svg" xmlns:i="&ns_ai;"><switch><foreignObject width="1" height="1"/><g/></switch></svg>'];
        yield 'compressed' => [(string) gzencode(self::svg('<g/>'))];
        yield 'prefixed root' => ['<svg:svg xmlns:svg="http://www.w3.org/2000/svg"/>'];
    }

    /**
     * @dataProvider provideActive
     */
    public function testActiveImages(string $svg): void
    {
        static::assertTrue(SvgInspector::isActive($svg));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideActive(): iterable
    {
        yield 'script' => [self::svg('<script>1</script>')];
        yield 'script with prefix' => [self::svg('<x:script xmlns:x="http://www.w3.org/2000/svg">1</x:script>')];
        yield 'event attribute' => [self::svg('<g onload="1"/>')];
        yield 'event attribute of the root' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="1"/>'];
        yield 'script address' => [self::svg('<a xlink:href="java&#10;script:1">x</a>')];
        yield 'data document' => [self::svg('<use href="data:image/svg+xml;base64,AA=="/>')];
        yield 'animated address' => [self::svg('<animate attributeName="xlink:href" to="#"/>')];
        yield 'animated values' => [self::svg('<animate attributeName="x" values="#;javascript:1"/>')];
        yield 'html frame' => [self::svg('<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="#"/></foreignObject>')];
        yield 'style sheet' => ['<?xml-stylesheet href="a.xsl"?>' . self::svg('')];
        yield 'entity with markup' => ['<!DOCTYPE svg [<!ENTITY a "<g/>">]>' . self::svg('&a;')];
        yield 'entity in an address' => ['<!DOCTYPE svg [<!ENTITY a "java"><!ENTITY b "script:1">]>' . self::svg('<a href="&a;&b;"/>')];
        yield 'external entity' => ['<!DOCTYPE svg [<!ENTITY a SYSTEM "a.txt">]>' . self::svg('')];
        yield 'compressed script' => [(string) gzencode(self::svg('<script/>'))];
        yield 'not closed' => ['<svg xmlns="http://www.w3.org/2000/svg"><g>'];
        yield 'other document' => ['<html xmlns="http://www.w3.org/1999/xhtml"/>'];
        yield 'text' => ['text'];
        yield 'empty' => [''];
        yield 'other encoding' => [mb_convert_encoding(self::svg('<g/>'), 'UTF-16')];
    }

    public function testFileNames(): void
    {
        static::assertTrue(SvgInspector::hasSvgName('logo.SVG'));
        static::assertTrue(SvgInspector::hasSvgName('logo.svgz'));
        static::assertTrue(SvgInspector::hasSvgName('logo.svg.gz'));
        static::assertFalse(SvgInspector::hasSvgName('svg.png'));
    }

    private static function svg(string $content): string
    {
        return '<svg ' . self::NAMESPACES . '>' . $content . '</svg>';
    }
}
