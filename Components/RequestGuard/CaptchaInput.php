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

namespace Sw5CommunitySecurity\Components\RequestGuard;

/**
 * Input of the captcha method "legacy": the solution always has five
 * characters (Components/Captcha/LegacyCaptcha.php). Other methods do not
 * send the start value.
 */
final class CaptchaInput
{
    public const START_VALUE = 'sRand';
    public const INPUT = 'sCaptcha';

    /**
     * Never a solution: solutions consist of hexadecimal digits.
     */
    public const WRONG = '-----';

    private const LENGTH = 5;

    /**
     * @param mixed $startValue
     * @param mixed $input
     */
    public static function isIncomplete($startValue, $input): bool
    {
        if ($startValue === null || $startValue === '') {
            return false;
        }

        return !\is_string($startValue) || !\is_string($input) || \strlen(str_replace(' ', '', $input)) !== self::LENGTH;
    }
}
