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

namespace Sw5CommunitySecurity\Components\UploadGuard;

use XMLReader;

/**
 * Finds active content in SVG images: browsers run script in an SVG file that
 * is opened directly, with the rights of the shop's domain.
 *
 * The file is read as XML like a browser does; what cannot be read is refused.
 * Drawings from the usual programs pass, including their name entities and
 * empty foreignObject elements.
 *
 * Free of Shopware dependencies to keep it unit-testable.
 */
final class SvgInspector
{
    private const MAX_SIZE = 20971520;

    private const ELEMENTS = [
        'script', 'handler', 'listener', 'iframe', 'frame', 'object', 'embed', 'applet',
        'form', 'meta', 'base', 'link', 'audio', 'video', 'portal',
    ];

    private const ADDRESS_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'data', 'srcdoc', 'to', 'from', 'by', 'values'];

    private const IMAGE_DATA = '~^data:image/(?:png|gif|jpe?g|webp)[;,]~';

    /**
     * File name of an SVG image, also with further extensions.
     */
    public static function hasSvgName(string $name): bool
    {
        return preg_match('/\.svgz?(?:\.|\s*$)/i', $name) === 1;
    }

    public static function isActive(string $content): bool
    {
        if (strncmp($content, "\x1f\x8b", 2) === 0) {
            $content = @gzdecode($content, self::MAX_SIZE);
        }
        // Without null bytes the encoding is compatible with ASCII, so the
        // document type can be searched as text.
        if (!\is_string($content) || trim($content) === '' || \strlen($content) >= self::MAX_SIZE
            || strpos($content, "\0") !== false || self::hasUnsafeDocumentType($content)) {
            return true;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            return self::hasActiveNodes($content);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Drawing programs declare entities for namespace addresses. Entities
     * with markup, references or an external source are refused.
     */
    private static function hasUnsafeDocumentType(string $content): bool
    {
        if (stripos($content, '<!ENTITY') === false) {
            return false;
        }

        $declarations = preg_match_all('/<!ENTITY/i', $content);
        $harmless = preg_match_all('/<!ENTITY\s+[\w.\-]+\s+(?:"[^"<&%]*"|\'[^\'<&%]*\')\s*>/', $content);

        return $declarations !== $harmless;
    }

    private static function hasActiveNodes(string $content): bool
    {
        $reader = new XMLReader();
        // PHP 7.4 to 8.x: works on the object in all versions.
        // @phpstan-ignore staticMethod.dynamicCall
        if ($reader->XML($content, null, \LIBXML_NONET) === false) {
            return true;
        }

        $isRoot = true;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ENTITY_REF
                || ($reader->nodeType === XMLReader::PI && strtolower($reader->name) === 'xml-stylesheet')) {
                return true;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            $element = strtolower($reader->localName);
            if (($isRoot && $element !== 'svg') || \in_array($element, self::ELEMENTS, true) || self::hasActiveAttributes($reader)) {
                return true;
            }
            $isRoot = false;
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level === \LIBXML_ERR_FATAL) {
                return true;
            }
        }

        // No element at all
        return $isRoot;
    }

    private static function hasActiveAttributes(XMLReader $reader): bool
    {
        $isActive = false;
        while (!$isActive && $reader->moveToNextAttribute()) {
            $name = strtolower($reader->localName);
            $value = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $reader->value));
            $isActive = strncmp($name, 'on', 2) === 0
                || $name === 'srcdoc'
                || ($name === 'attributename' && preg_match('/^(?:.*:)?(?:on.*|href)$/', $value) === 1)
                || (\in_array($name, self::ADDRESS_ATTRIBUTES, true) && self::hasScriptAddress($value));
        }
        $reader->moveToElement();

        return $isActive;
    }

    /**
     * Animations have several values, separated by ";".
     */
    private static function hasScriptAddress(string $value): bool
    {
        if (strncmp($value, 'data:', 5) === 0) {
            return preg_match(self::IMAGE_DATA, $value) !== 1;
        }

        return preg_match('/(?:^|;)(?:javascript|vbscript|data):/', $value) === 1;
    }
}
