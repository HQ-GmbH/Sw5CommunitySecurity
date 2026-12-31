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

/**
 * Embedded images (data addresses): the core derives the file extension from
 * the media type (Components/Api/Resource/Media.php, uploadBase64File()), so
 * only the media types of images are accepted.
 */
final class EmbeddedImageType
{
    /**
     * The core treats an address as embedded image if it contains this text.
     */
    private const MARKER = 'data:image';

    private const IMAGE_PATTERN = '~^data:image/(?:png|p?jpe?g|gif|webp|avif|svg\+xml|bmp|x-ms-bmp|tiff|x-icon|vnd\.microsoft\.icon)[;,]~Di';

    public static function isAllowed(string $source): bool
    {
        return stripos($source, self::MARKER) === false || preg_match(self::IMAGE_PATTERN, $source) === 1;
    }
}
