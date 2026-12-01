<?php

/**
 * PSR-specific interface-to-implementation mappings
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use GuzzleHttp\Client;
use Lcobucci\Clock\SystemClock;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{
    RequestFactoryInterface,
    ResponseFactoryInterface,
    ServerRequestFactoryInterface,
    StreamFactoryInterface,
    UploadedFileFactoryInterface,
    UriFactoryInterface,
};
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use OpenEMR\Common\Http\Psr17Factory;
use Symfony\Component\Cache\Psr16Cache;

return [
    // PSR-3
    LoggerInterface::class => Logger::class,

    // PSR-16
    CacheInterface::class => Psr16Cache::class,

    // PSR-17
    RequestFactoryInterface::class => Psr17Factory::class,
    ResponseFactoryInterface::class => Psr17Factory::class,
    ServerRequestFactoryInterface::class => Psr17Factory::class,
    StreamFactoryInterface::class => Psr17Factory::class,
    UploadedFileFactoryInterface::class => Psr17Factory::class,
    UriFactoryInterface::class => Psr17Factory::class,

    // PSR-18
    ClientInterface::class => Client::class,

    // PSR-20
    ClockInterface::class => SystemClock::class,

    // Future (not all will necessarily be added):
    // 6: Caching (item pools)
    // 7: HTTP Messages
    // 11: NO! Putting the container in the container means you're doing it wrong.
    // 13: Hypermedia Links
    // 14: Event Dispatcher
    // 15: HTTP Handlers
];
