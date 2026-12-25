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
 * Decides from where the REST API may load a file by its address: from public
 * web addresses, the domains of the shop and embedded data. Everything else
 * (internal addresses, FTP, files of the server) needs an entry in the plugin
 * setting "apiMediaSources".
 *
 * Entries are separated by line breaks, commas or semicolons:
 *  - host name or IP address, optionally with a port: web server
 *  - ftp://host or ftps://host: FTP server
 *  - absolute path: directory of the server, including its subdirectories
 *
 * PHP resolves the name again when it opens the address and follows
 * redirects; this check cannot see either.
 *
 * Deliberately free of Shopware dependencies to keep it unit-testable.
 */
final class MediaSourcePolicy
{
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    private const FTP_SCHEMES = ['ftp', 'ftps'];

    /**
     * Ranges that are not covered by PHP's flags for private and reserved addresses.
     */
    private const INTERNAL_RANGES = [
        ['0.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['192.0.0.0', 24],
        ['198.18.0.0', 15],
        ['224.0.0.0', 4],
        ['::', 96],
        ['64:ff9b::', 32],
        ['2002::', 16],
        ['fe80::', 10],
        ['fec0::', 10],
        ['ff00::', 8],
    ];

    private const IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @var array<string, true>
     */
    private array $webHosts = [];

    /**
     * @var array<string, true>
     */
    private array $ftpHosts = [];

    /**
     * @var list<string>
     */
    private array $directories = [];

    /**
     * @var array<string, true>
     */
    private array $shopHosts = [];

    /**
     * @readonly
     *
     * @var callable(string): list<string>
     */
    private $resolver;

    /**
     * @param list<string>                   $shopHosts domains of the shop, optionally with a port
     * @param callable(string): list<string> $resolver  returns all IP addresses of a host name
     */
    public function __construct(string $entries, array $shopHosts, callable $resolver)
    {
        $this->resolver = $resolver;
        foreach ($shopHosts as $host) {
            $host = self::normalizeHost($host);
            if ($host !== '') {
                $this->shopHosts[$host] = true;
            }
        }

        $parts = preg_split('/[\r\n,;]+/', $entries, -1, \PREG_SPLIT_NO_EMPTY);
        foreach (\is_array($parts) ? $parts : [] as $entry) {
            $this->addEntry(trim($entry));
        }
    }

    public function isAllowed(string $source): bool
    {
        if ($source === '' || preg_match('/[\x00-\x1f\x7f]/', $source) === 1) {
            return false;
        }

        if (strncmp($source, 'data:', 5) === 0) {
            return true;
        }

        if (preg_match('~^([a-z][a-z0-9+.\-]*)://~i', $source, $match) !== 1) {
            return $this->isAllowedFile($source);
        }

        $scheme = strtolower($match[1]);
        if ($scheme === 'file') {
            return $this->isAllowedFile((string) substr($source, \strlen('file://')));
        }

        $host = parse_url($source, \PHP_URL_HOST);
        if (!\is_string($host) || !self::isHostName($host)) {
            return false;
        }
        $host = self::normalizeHost($host);
        $port = parse_url($source, \PHP_URL_PORT);
        $port = \is_int($port) ? $port : null;

        if (\in_array($scheme, self::FTP_SCHEMES, true)) {
            return isset($this->ftpHosts[$host]);
        }

        return isset(self::DEFAULT_PORTS[$scheme]) && $this->isAllowedWebAddress($host, $port, self::DEFAULT_PORTS[$scheme]);
    }

    public static function isPublicAddress(string $address): bool
    {
        $bytes = @inet_pton($address);
        if (!\is_string($bytes)) {
            return false;
        }
        if (\strlen($bytes) === 16 && strncmp($bytes, self::IPV4_MAPPED_PREFIX, 12) === 0) {
            $bytes = (string) substr($bytes, 12);
        }

        foreach (self::INTERNAL_RANGES as [$range, $prefix]) {
            $rangeBytes = (string) inet_pton($range);
            if (\strlen($rangeBytes) === \strlen($bytes) && self::matches($bytes, $rangeBytes, $prefix)) {
                return false;
            }
        }

        return filter_var(inet_ntop($bytes), \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function isAllowedWebAddress(string $host, ?int $port, int $defaultPort): bool
    {
        $withPort = $host . ':' . ($port ?? $defaultPort);
        if (isset($this->webHosts[$host]) || isset($this->webHosts[$withPort]) || isset($this->shopHosts[$withPort])) {
            return true;
        }
        if (isset($this->shopHosts[$host]) && ($port === null || \in_array($port, self::DEFAULT_PORTS, true))) {
            return true;
        }

        $literal = trim($host, '[]');
        $addresses = filter_var($literal, \FILTER_VALIDATE_IP) !== false ? [$literal] : ($this->resolver)($host);
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                return false;
            }
        }

        return $addresses !== [];
    }

    private function isAllowedFile(string $path): bool
    {
        if ($this->directories === []) {
            return false;
        }

        // Resolves "..", so a path cannot leave the directory.
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        foreach ($this->directories as $directory) {
            $directory = realpath($directory);
            if ($directory !== false && $directory !== '/' && strncmp($real, $directory . '/', \strlen($directory) + 1) === 0) {
                return true;
            }
        }

        return false;
    }

    private function addEntry(string $entry): void
    {
        if ($entry === '') {
            return;
        }
        if ($entry[0] === '/') {
            $this->directories[] = $entry;

            return;
        }

        $isFtp = preg_match('~^ftps?://~i', $entry) === 1;
        $host = rtrim((string) preg_replace('~^(?:https?|ftps?)://~i', '', $entry), '/');
        $name = filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
        if (!self::isHostName((string) preg_replace('/(?<=[^:]):\d{1,5}$/D', '', $name))) {
            return;
        }

        $name = self::normalizeHost($name);
        if ($isFtp) {
            $this->ftpHosts[$name] = true;
        } else {
            $this->webHosts[$name] = true;
        }
    }

    private static function isHostName(string $host): bool
    {
        return preg_match('/^(?:[a-z0-9_](?:[a-z0-9._\-]*)|\[[0-9a-f:.]+\])$/iD', $host) === 1;
    }

    private static function normalizeHost(string $host): string
    {
        return rtrim(strtolower(trim($host)), '.');
    }

    private static function matches(string $bytes, string $range, int $prefix): bool
    {
        $whole = intdiv($prefix, 8);
        if (strncmp($bytes, $range, $whole) !== 0) {
            return false;
        }
        $rest = $prefix % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $rest) & 0xFF;

        return (\ord($bytes[$whole]) & $mask) === (\ord($range[$whole]) & $mask);
    }
}
