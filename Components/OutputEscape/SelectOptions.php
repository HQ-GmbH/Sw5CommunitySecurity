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
 * Encodes the entries of a selection field that Shopware has already written
 * as HTML (Controllers/Frontend/Forms.php, _createInputElement()). Entities
 * in the texts are kept.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class SelectOptions
{
    /**
     * Mark for required fields, replaced by the template.
     */
    private const REQUIRED_MARK = '%*%';

    public static function encode(string $html, string $label, string $values): string
    {
        $texts = array_merge([$label, $label . self::REQUIRED_MARK], explode(';', $values));
        // Longer texts first, so that a text within another one does not split it.
        usort($texts, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        $replacements = [];
        foreach ($texts as $text) {
            $encoded = htmlspecialchars($text, \ENT_QUOTES, 'UTF-8', false);
            if ($encoded !== $text && $encoded !== '') {
                $replacements['>' . $text . '</option>'] = '>' . $encoded . '</option>';
            }
        }

        // strtr() does not replace within its own results.
        return $replacements !== [] ? strtr($html, $replacements) : $html;
    }
}
