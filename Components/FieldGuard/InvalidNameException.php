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

namespace Sw5CommunitySecurity\Components\FieldGuard;

use RuntimeException;

/**
 * Thrown when a name with characters that are not allowed is about to be
 * saved. The message names the field, never the value.
 */
final class InvalidNameException extends RuntimeException
{
}
