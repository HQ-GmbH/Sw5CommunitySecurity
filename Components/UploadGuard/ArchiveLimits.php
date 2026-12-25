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

use ZipArchive;

/**
 * Limits for ZIP archives that Shopware unpacks completely (import of
 * shopping worlds), according to the directory of the archive.
 */
final class ArchiveLimits
{
    public const MAX_FILES = 5000;

    public const MAX_BYTES = 1073741824;

    /**
     * False for files that are no ZIP archive; Shopware rejects those itself.
     */
    public static function isExceeded(string $path, int $maxFiles = self::MAX_FILES, int $maxBytes = self::MAX_BYTES): bool
    {
        if (!class_exists(ZipArchive::class) || !is_file($path)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }

        $exceeded = $zip->numFiles > $maxFiles;
        $bytes = 0;
        for ($i = 0; !$exceeded && $i < $zip->numFiles; ++$i) {
            $entry = $zip->statIndex($i);
            $bytes += \is_array($entry) ? (int) $entry['size'] : 0;
            $exceeded = $bytes > $maxBytes;
        }
        $zip->close();

        return $exceeded;
    }
}
