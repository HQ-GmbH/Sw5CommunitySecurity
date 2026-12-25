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

use Psr\Log\LoggerInterface;
use Shopware\Components\Api\Exception\CustomValidationException;
use Shopware\Components\StreamProtocolValidatorInterface;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

/**
 * Decorates Shopware's service "shopware.components.stream_protocol_validator",
 * which every load of a file by its address asks
 * (Shopware\Components\Api\Resource\Media). Requests of the REST API are
 * checked against MediaSourcePolicy as well; backend, console and imports of
 * shopping worlds keep Shopware's rules.
 */
final class ApiMediaSourceValidator implements StreamProtocolValidatorInterface
{
    /**
     * @readonly
     */
    private StreamProtocolValidatorInterface $inner;

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(StreamProtocolValidatorInterface $inner, DefaultShopConfigSource $config, ContainerInterface $container, LoggerInterface $logger)
    {
        $this->inner = $inner;
        $this->config = $config;
        $this->container = $container;
        $this->logger = $logger;
    }

    /**
     * @param string $url
     *
     * @throws CustomValidationException
     *
     * @return bool
     */
    public function validate($url)
    {
        $valid = $this->inner->validate($url);
        if (!$this->isApiRequest()) {
            return $valid;
        }

        $config = $this->config->getForDefaultShop();
        if (!$config->apiGuardEnabled
            || (new MediaSourcePolicy($config->apiMediaSources, $this->shopHosts(), [HostAddresses::class, 'resolve']))->isAllowed($url)) {
            return $valid;
        }

        // Without the address: it can contain login data.
        $this->logger->warning('REST API request with a file from an address that is not allowed was rejected (plugin setting "apiMediaSources").');

        throw new CustomValidationException('The file cannot be loaded from this address. Allowed are public http and https addresses and embedded data; further sources can be entered in the settings of the plugin Community Security Guard.');
    }

    private function isApiRequest(): bool
    {
        $front = $this->container->get('front');
        $request = \is_object($front) && method_exists($front, 'Request') ? $front->Request() : null;

        return \is_object($request) && method_exists($request, 'getModuleName') && $request->getModuleName() === 'api';
    }

    /**
     * @return list<string>
     */
    private function shopHosts(): array
    {
        $connection = $this->container->get('dbal_connection');
        if (!\is_object($connection) || !method_exists($connection, 'fetchAll')) {
            return [];
        }

        try {
            $rows = $connection->fetchAll('SELECT host, hosts FROM s_core_shops');
        } catch (Throwable $e) {
            return [];
        }

        $hosts = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            foreach (\is_array($row) ? $row : [] as $value) {
                foreach (\is_string($value) ? explode("\n", $value) : [] as $host) {
                    $hosts[] = trim($host);
                }
            }
        }

        return $hosts;
    }
}
