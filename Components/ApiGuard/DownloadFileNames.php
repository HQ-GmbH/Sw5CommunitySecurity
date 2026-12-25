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

namespace Sw5CommunitySecurity\Components\ApiGuard;

use Sw5CommunitySecurity\Components\UploadGuard\UploadInspector;

/**
 * Finds download files (ESD) of products and variants in the data of a REST
 * API request, also nested and in batch requests, whose name is not allowed
 * for uploads. Shopware keeps the name of the address for the stored file.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class DownloadFileNames
{
    /**
     * @param array<array-key, mixed> $data
     */
    public static function containsBlocked(array $data, UploadInspector $inspector): bool
    {
        foreach ($data as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }
            if ($key === 'esd' && \array_key_exists('file', $value) && $value['file'] !== null
                && (!\is_string($value['file']) || $inspector->hasBlockedName($value['file']))) {
                return true;
            }
            if (self::containsBlocked($value, $inspector)) {
                return true;
            }
        }

        return false;
    }
}
