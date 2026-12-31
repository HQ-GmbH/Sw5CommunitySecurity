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
use Sw5CommunitySecurity\Components\Database\ShopHosts;
use Symfony\Component\DependencyInjection\ContainerInterface;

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
    private ShopHosts $shopHosts;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(StreamProtocolValidatorInterface $inner, DefaultShopConfigSource $config, ShopHosts $shopHosts, ContainerInterface $container, LoggerInterface $logger)
    {
        $this->inner = $inner;
        $this->config = $config;
        $this->shopHosts = $shopHosts;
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
        $config = $this->config->getForDefaultShop();
        // For every caller, not only the REST API: imports use the same code.
        if ($config->apiGuardEnabled && !EmbeddedImageType::isAllowed($url)) {
            $this->logger->warning('Embedded image with an unknown media type was rejected.');

            throw new CustomValidationException('The media type of the embedded image is not supported.');
        }

        if (!$this->isApiRequest()) {
            return $valid;
        }

        if (!$config->apiGuardEnabled
            || (new MediaSourcePolicy($config->apiMediaSources, $this->shopHosts->all(), [HostAddresses::class, 'resolve']))->isAllowed($url)) {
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
}
