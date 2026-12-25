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
 * Links to the newsletter in the browser ("/backend/newsletter?campaign=…&mailaddress=…&hash=…").
 *
 * Replaces the check value of the core (engine/Shopware/Controllers/Backend/
 * Newsletter.php, createHash()) in outgoing newsletters by one signed with the
 * secret of the installation.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class NewsletterLinks
{
    private const URL_PATTERN = '~[^"\'\s<>]*[?&;]hash=([0-9a-f]{32})(?![0-9a-zA-Z])[^"\'\s<>]*~';

    /**
     * @readonly
     */
    private string $secret;

    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    public function sign(int $addressId, int $campaignId): string
    {
        return hash_hmac('sha256', 'newsletter|' . $addressId . '|' . $campaignId, $this->secret);
    }

    /**
     * @param mixed $hash
     */
    public function isValid($hash, int $addressId, int $campaignId): bool
    {
        return \is_string($hash) && hash_equals($this->sign($addressId, $campaignId), $hash);
    }

    /**
     * Value the core compares with.
     */
    public static function coreHash(int $addressId, int $campaignId): string
    {
        return md5($addressId . '|' . $campaignId . '|');
    }

    /**
     * Replaces the value of the core in all links of a newsletter text.
     */
    public function rewrite(string $text): string
    {
        $rewritten = preg_replace_callback(self::URL_PATTERN, function (array $match): string {
            $url = $match[0];
            $hash = $match[1];
            $addressId = self::number($url, 'mailaddress');
            $campaignId = self::number($url, 'campaign');
            if ($addressId === null || $campaignId === null || $hash !== self::coreHash($addressId, $campaignId)) {
                return $url;
            }

            return str_replace('hash=' . $hash, 'hash=' . $this->sign($addressId, $campaignId), $url);
        }, $text);

        return $rewritten ?? $text;
    }

    private static function number(string $url, string $parameter): ?int
    {
        if (preg_match('/[?&;]' . $parameter . '=(\d{1,18})(?!\d)/', $url, $match) !== 1) {
            return null;
        }

        return (int) ($match[1] ?? 0);
    }
}
