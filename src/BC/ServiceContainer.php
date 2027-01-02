<?php

/**
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\BC;

use GuzzleHttp\{
    Client,
    ClientInterface as GuzzleClientInterface,
    RequestOptions,
};
use InvalidArgumentException;
use LogicException;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Http\Client\ClientInterface;
use Psr\Log\{
    LoggerInterface,
    NullLogger,
};
use OpenEMR\Common\Crypto;
use OpenEMR\Common\Logging;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Cache\CacheFactory;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\Manager;
use OpenEMR\Services\Storage\ManagerInterface;
use OpenEMR\Services\FHIR\ApiWriteAuditService;
use Twig\Environment as TwigEnvironment;
use Lcobucci\Clock\SystemClock;
use OpenEMR\Common\Http\Psr17Factory;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use OpenEMR\Common\Logging\SystemLogger;
use Psr\Http\Message\{
    RequestFactoryInterface,
    ResponseFactoryInterface,
    ServerRequestFactoryInterface,
    StreamFactoryInterface,
    UploadedFileFactoryInterface,
    UriFactoryInterface,
};
use Ramsey\Uuid\{
    UuidFactory,
    UuidFactoryInterface,
};

/**
 * Utility class for accessing common system services.
 *
 * While we eventually want to support a PSR-11 container and service
 * auto-wiring, there's a lot of work to get to that point. Going through this
 * wrapper rather than inline `new`/`instance`/`factory`/etc calls, and
 * referencing interfaces instead of implementations, should ease the eventual
 * migration.
 *
 * Prefer the static methods in this class over `new`ing the underlying
 * utilities directly.
 */
class ServiceContainer
{
    /** @var array<class-string, object> */
    private static array $overrides = [];

    /** @var array<class-string, object> */
    private static array $cache = [];

    /**
     * Reset all registered overrides and cached instances. For testing only.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::$overrides = [];
        self::$cache = [];
    }

    /**
     * Override a service with a custom implementation.
     *
     * Modules can use this during bootstrap to provide alternative
     * implementations of core services. Last override wins.
     *
     * @template T of object
     * @param class-string<T> $interface
     * @param T $instance
     * @throws InvalidArgumentException if instance doesn't implement interface
     */
    public static function override(string $interface, object $instance): void
    {
        if (!($instance instanceof $interface)) {
            throw new InvalidArgumentException(sprintf(
                '%s does not implement %s',
                $instance::class,
                $interface,
            ));
        }
        self::$overrides[$interface] = $instance;
        unset(self::$cache[$interface]);
    }

    /**
     * Resolve a service from cache, overrides, or create via default factory.
     *
     * @template T of object
     * @param class-string<T> $interface
     * @param callable(): T $default
     * @return T
     */
    private static function resolveOrCreate(string $interface, callable $default): object
    {
        if (array_key_exists($interface, self::$cache)) {
            /** @var T */
            return self::$cache[$interface];
        }
        /** @var T */
        $instance = self::$overrides[$interface] ?? $default();
        self::$cache[$interface] = $instance;
        return $instance;
    }

    /**
     * The application's PSR-16 cache for the current site. See CacheFactory for the backend.
     */
    public static function getCache(): CacheInterface
    {
        return self::resolveOrCreate(
            CacheInterface::class,
            static fn(): CacheInterface => CacheFactory::forSite(
                OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'),
            ),
        );
    }

    /**
     * Claims that hold across the workers sharing the site's cache. See CacheFactory for the
     * backend; a deployment that overrides the cache with a shared one overrides this too.
     */
    public static function getClaimStore(): ClaimStoreInterface
    {
        return self::resolveOrCreate(
            ClaimStoreInterface::class,
            static fn(): ClaimStoreInterface => CacheFactory::claimStoreForSite(
                OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'),
                self::getCache(),
            ),
        );
    }

    public static function getClock(): ClockInterface
    {
        return self::resolveOrCreate(
            ClockInterface::class,
            // @phpstan-ignore openemr.deprecatedSqlFunction
            static fn(): SystemClock => SystemClock::fromSystemTimezone(),
        );
    }

    public static function getCrypto(): Crypto\CryptoInterface
    {
        return self::resolveOrCreate(
            Crypto\CryptoInterface::class,
            static fn(): Crypto\CryptoGen => new Crypto\CryptoGen(),
        );
    }

    /**
     * Guzzle Client. This builds on the pure PSR-18 interface by adding:
     * 1) Async request handling options
     * 2) Request-specific options (an array keyed by RequestOptions constants)
     *
     * While we generally prefer binding to vendor-agnostic interfaces,
     * pragmatism wins out here - there's often a _lot_ of boilerplate in
     * constructing all of the PSR messages.
     */
    public static function getGuzzle(): GuzzleClientInterface & ClientInterface
    {
        $client = self::resolveOrCreate(
            GuzzleClientInterface::class,
            static fn(): Client => new Client([
                // See config/services.php for details
                RequestOptions::ALLOW_REDIRECTS => true,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => 15,
            ]),
        );
        // This is just to make PHPStan happy, the native return type will
        // flare up if this were to actually fail.
        assert($client instanceof ClientInterface);
        return $client;
    }

    /**
     * Pure PSR-18 client; this will return 4xx/5xx for the caller to handle
     */
    public static function getHttpClient(): ClientInterface
    {
        return self::resolveOrCreate(
            ClientInterface::class,
            static fn(): ClientInterface&GuzzleClientInterface => self::getGuzzle(),
        );
    }

    public static function getLogger(): LoggerInterface
    {
        return self::resolveOrCreate(
            LoggerInterface::class,
            static function (): NullLogger|SystemLogger {
                if (defined('PHPUNIT_COMPOSER_INSTALL')) {
                    return new NullLogger();
                }
                return new Logging\SystemLogger();
            },
        );
    }

    public static function getApiWriteAuditService(): ApiWriteAuditService
    {
        return self::resolveOrCreate(
            ApiWriteAuditService::class,
            static fn(): ApiWriteAuditService => new ApiWriteAuditService(),
        );
    }

    public static function getRequestFactory(): RequestFactoryInterface
    {
        return self::resolveOrCreate(
            RequestFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getResponseFactory(): ResponseFactoryInterface
    {
        return self::resolveOrCreate(
            ResponseFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getServerRequestFactory(): ServerRequestFactoryInterface
    {
        return self::resolveOrCreate(
            ServerRequestFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getSiteInstallState(): SiteInstallState
    {
        return self::resolveOrCreate(
            SiteInstallState::class,
            static function (): SiteInstallState {
                $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
                if ($siteDir === '') {
                    throw new LogicException('OE_SITE_DIR not set');
                }
                $sqlconfPath = $siteDir . '/sqlconf.php';
                if (!file_exists($sqlconfPath)) {
                    return new SiteInstallState(false);
                }
                $config = (static function (string $path): mixed {
                    require $path;
                    return $config ?? null;
                })($sqlconfPath);
                return new SiteInstallState($config === 1);
            },
        );
    }

    public static function getStreamFactory(): StreamFactoryInterface
    {
        return self::resolveOrCreate(
            StreamFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getStorageManager(): ManagerInterface
    {
        return self::resolveOrCreate(
            ManagerInterface::class,
            static function (): Manager {
                $manager = new Manager();
                $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
                foreach (Location::cases() as $location) {
                    $path = $siteDir . '/' . $location->getDefaultPath();
                    $manager->register(
                        $location,
                        new Filesystem(new LocalFilesystemAdapter($path)),
                    );
                }
                return $manager;
            },
        );
    }

    public static function getTwig(): TwigEnvironment
    {
        return self::resolveOrCreate(
            TwigEnvironment::class,
            static fn(): TwigEnvironment => (new TwigContainer(null, OEGlobalsBag::getInstance()->getKernel()))
                ->getTwig(),
        );
    }

    public static function getUploadedFileFactory(): UploadedFileFactoryInterface
    {
        return self::resolveOrCreate(
            UploadedFileFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getUriFactory(): UriFactoryInterface
    {
        return self::resolveOrCreate(
            UriFactoryInterface::class,
            static fn(): Psr17Factory => new Psr17Factory(),
        );
    }

    public static function getUuidFactory(): UuidFactoryInterface
    {
        return self::resolveOrCreate(
            UuidFactoryInterface::class,
            static fn(): UuidFactory => new UuidFactory(),
        );
    }
}
