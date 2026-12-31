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

namespace Sw5CommunitySecurity\Components\ApiAccess;

/**
 * Checks whether a "Forwarded" header can be read in full. Only then the
 * client address derived from it is reliable.
 */
final class ForwardedHeader
{
    /**
     * Far above real proxy chains, below the limit of the parser.
     */
    private const MAX_LENGTH = 2000;

    public static function isReadable(string $header): bool
    {
        // Text and closed quoted strings (RFC 9110), nothing else.
        return \strlen($header) <= self::MAX_LENGTH
            && preg_match('/^(?:[^"]++|"(?:[^"\\\\]++|\\\\.)*+")*+$/Ds', $header) === 1;
    }
}
