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

namespace Sw5CommunitySecurity\Tests\Unit\Components\ApiGuard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\ApiGuard\MediaSourcePolicy;

final class MediaSourcePolicyTest extends TestCase
{
    private const ADDRESSES = [
        'images.example.com' => ['93.184.216.34', '2606:2800:220:1::1'],
        'internal.example.com' => ['192.168.1.20'],
        'mixed.example.com' => ['93.184.216.34', '10.0.0.5'],
        'shop.example.com' => ['127.0.0.1'],
        '2130706433' => ['127.0.0.1'],
        '127.1' => ['127.0.0.1'],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicSources(): iterable
    {
        yield 'https' => ['https://images.example.com/a%20b.jpg?x=1'];
        yield 'http with port and login' => ['http://user:pw@images.example.com:8080/a.jpg'];
        yield 'upper case' => ['HTTPS://IMAGES.example.com./a.jpg'];
        yield 'public address' => ['https://93.184.216.34/a.jpg'];
        yield 'embedded data' => ['data:image/png;base64,iVBORw0KGgo='];
        yield 'domain of the shop' => ['https://shop.example.com/media/image/a.jpg'];
    }

    #[DataProvider('publicSources')]
    public function testPublicSourcesAreAllowed(string $source): void
    {
        static::assertTrue(self::policy('')->isAllowed($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherSources(): iterable
    {
        yield 'empty' => [''];
        yield 'relative path' => ['config.example'];
        yield 'absolute path' => ['/var/www/import/a.jpg'];
        yield 'file' => ['file:///var/www/import/a.jpg'];
        yield 'path with two slashes' => ['//images.example.com/a.jpg'];
        yield 'ftp' => ['ftp://images.example.com/a.jpg'];
        yield 'other wrapper' => ['php://input'];
        yield 'internal name' => ['http://internal.example.com/a.jpg'];
        yield 'one of several addresses is internal' => ['http://mixed.example.com/a.jpg'];
        yield 'unknown name' => ['http://unknown.example.com/a.jpg'];
        yield 'loopback' => ['http://127.0.0.1/a.jpg'];
        yield 'loopback as a number' => ['http://2130706433/a.jpg'];
        yield 'short loopback' => ['http://127.1/a.jpg'];
        yield 'loopback IPv6' => ['http://[::1]/a.jpg'];
        yield 'mapped IPv4' => ['http://[::ffff:10.0.0.1]/a.jpg'];
        yield 'link-local' => ['http://169.254.169.254/'];
        yield 'domain of the shop with another port' => ['http://shop.example.com:9200/'];
        yield 'control character' => ["http://images.example.com/a\r\nb"];
        yield 'backslash in the host' => ['http://images.example.com\\@internal.example.com/a.jpg'];
        yield 'without host' => ['http:///a.jpg'];
    }

    #[DataProvider('otherSources')]
    public function testOtherSourcesAreRejected(string $source): void
    {
        static::assertFalse(self::policy('')->isAllowed($source));
    }

    public function testConfiguredHosts(): void
    {
        $policy = self::policy("internal.example.com\n10.0.0.7:8080, ftp://files.example.com; http://[fd00::1]/ ; fd00::2");

        static::assertTrue($policy->isAllowed('http://internal.example.com:81/a.jpg'));
        static::assertTrue($policy->isAllowed('http://10.0.0.7:8080/a.jpg'));
        static::assertFalse($policy->isAllowed('http://10.0.0.7/a.jpg'));
        static::assertFalse($policy->isAllowed('http://10.0.0.8:8080/a.jpg'));
        static::assertTrue($policy->isAllowed('ftp://user:pw@files.example.com/a.jpg'));
        static::assertFalse($policy->isAllowed('ftp://internal.example.com/a.jpg'));
        static::assertFalse($policy->isAllowed('http://files.example.com/a.jpg'));
        static::assertTrue($policy->isAllowed('http://[fd00::1]/a.jpg'));
        static::assertTrue($policy->isAllowed('http://[fd00::2]/a.jpg'));
    }

    public function testConfiguredDirectory(): void
    {
        $root = sys_get_temp_dir() . '/sw5cs-media-' . bin2hex(random_bytes(6));
        mkdir($root . '/import/sub', 0o700, true);
        mkdir($root . '/import-other', 0o700);
        foreach (['/import/a b.jpg', '/import/sub/b.jpg', '/import-other/c.jpg', '/d.jpg'] as $file) {
            touch($root . $file);
        }
        symlink($root . '/d.jpg', $root . '/import/link.jpg');

        try {
            $policy = self::policy($root . '/import/');
            static::assertTrue($policy->isAllowed($root . '/import/a b.jpg'));
            static::assertTrue($policy->isAllowed('file://' . $root . '/import/sub/b.jpg'));
            static::assertFalse($policy->isAllowed($root . '/import/../d.jpg'));
            static::assertFalse($policy->isAllowed($root . '/import/link.jpg'));
            static::assertFalse($policy->isAllowed($root . '/import-other/c.jpg'));
            static::assertFalse($policy->isAllowed($root . '/import/missing.jpg'));
            static::assertFalse(self::policy('/')->isAllowed($root . '/d.jpg'));
        } finally {
            foreach (['/import/link.jpg', '/import/a b.jpg', '/import/sub/b.jpg', '/import-other/c.jpg', '/d.jpg'] as $file) {
                unlink($root . $file);
            }
            foreach (['/import/sub', '/import', '/import-other', ''] as $directory) {
                rmdir($root . $directory);
            }
        }
    }

    public function testPublicAddresses(): void
    {
        foreach (['93.184.216.34', '2606:2800:220:1::1', '::ffff:93.184.216.34'] as $address) {
            static::assertTrue(MediaSourcePolicy::isPublicAddress($address), $address);
        }
        foreach (['10.1.2.3', '172.16.0.1', '192.168.0.1', '100.64.0.1', '100.127.255.255', '0.0.0.0', '198.19.0.1', '224.0.0.1', '255.255.255.255', '::', 'fd00::1', 'fe80::1', 'ff02::1', '64:ff9b::a00:1', '2002:a00:1::', 'x'] as $address) {
            static::assertFalse(MediaSourcePolicy::isPublicAddress($address), $address);
        }
    }

    private static function policy(string $entries): MediaSourcePolicy
    {
        return new MediaSourcePolicy($entries, ['shop.example.com', ''], static fn (string $host): array => self::ADDRESSES[$host] ?? []);
    }
}
