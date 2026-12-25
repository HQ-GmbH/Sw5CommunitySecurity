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

namespace Sw5CommunitySecurity\Components\LinkGuard;

/**
 * Whether the storefront may show a shopping world: active and within its
 * period. Previews have their own check in the core
 * (engine/Shopware/Controllers/Widgets/Emotion.php, indexAction()).
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class EmotionVisibility
{
    /**
     * @param array<string, mixed> $row columns active, valid_from, valid_to, preview_id of s_emotion
     * @param string               $now "Y-m-d H:i:s" in the time zone of the shop
     */
    public static function isVisible(array $row, string $now): bool
    {
        // Previews have a secret of their own, which the core checks.
        if ((int) self::text($row['preview_id'] ?? null) > 0) {
            return true;
        }

        $from = self::text($row['valid_from'] ?? null);
        $to = self::text($row['valid_to'] ?? null);

        return self::text($row['active'] ?? null) === '1'
            && ($from === '' || $from <= $now)
            && ($to === '' || strncmp($to, '0000', 4) === 0 || $to >= $now);
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
