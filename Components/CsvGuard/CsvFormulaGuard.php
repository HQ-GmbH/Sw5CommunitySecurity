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

namespace Sw5CommunitySecurity\Components\CsvGuard;

/**
 * Spreadsheet programs run cells that start with "=", "+", "-" or "@" (also
 * after a tab or line break) as formulas. Such cells of an export get a
 * leading apostrophe, so they are shown as text. Plain numbers stay unchanged.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class CsvFormulaGuard
{
    private const BOM = "\xEF\xBB\xBF";

    private const NUMBER = '/^[+-]?\d[\d.,]*(?:[eE][+-]?\d+)?\s?%?$/';

    public static function cell(string $value): string
    {
        $first = ltrim($value, " \t\r\n\0\x0B");
        if ($first === '' || strpos('=+-@', $first[0]) === false || preg_match(self::NUMBER, $first) === 1) {
            return $value;
        }

        return "'" . $value;
    }

    /**
     * Complete CSV text as written by fputcsv() with ";", optionally with BOM.
     */
    public static function text(string $csv): string
    {
        $hasBom = strncmp($csv, self::BOM, 3) === 0;
        $input = fopen('php://temp', 'w+b');
        $output = fopen('php://temp', 'w+b');
        if ($input === false || $output === false) {
            return $csv;
        }

        fwrite($input, $hasBom ? (string) substr($csv, 3) : $csv);
        rewind($input);
        while (\is_array($row = fgetcsv($input, 0, ';', '"', '\\'))) {
            if ($row === [null]) {
                fwrite($output, "\n");
                continue;
            }
            fputcsv($output, array_map(static fn (?string $cell): string => self::cell((string) $cell), $row), ';', '"', '\\');
        }
        rewind($output);
        $result = stream_get_contents($output);
        fclose($input);
        fclose($output);

        return $result === false ? $csv : ($hasBom ? self::BOM : '') . $result;
    }
}
