<?php

/**
 * ServiceContainer Smoke Tests
 *
 * Tests that ServiceContainer methods return the expected interface types.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use InvalidArgumentException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use Firehed\Container\Builder;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Console\Command\InstallCommand;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use PHPUnit\Framework\TestCase;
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
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Twig\Environment as TwigEnvironment;

/**
 * Smoke tests intentionally verify runtime types match declared types.
 */
final class ServiceContainerTest extends TestCase
{
    public function testGetClock(): void
    {
        $clock = ServiceContainer::getClock();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(ClockInterface::class, $clock);
    }

    public function testGetCrypto(): void
    {
        $crypto = ServiceContainer::getCrypto();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(CryptoInterface::class, $crypto);
    }

    public function testGetLogger(): void
    {
        $logger = ServiceContainer::getLogger();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }

    public function testGetRequestFactory(): void
    {
        $factory = ServiceContainer::getRequestFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(RequestFactoryInterface::class, $factory);
    }

    public function testGetResponseFactory(): void
    {
        $factory = ServiceContainer::getResponseFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(ResponseFactoryInterface::class, $factory);
    }

    public function testGetServerRequestFactory(): void
    {
        $factory = ServiceContainer::getServerRequestFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(ServerRequestFactoryInterface::class, $factory);
    }

    public function testGetStreamFactory(): void
    {
        $factory = ServiceContainer::getStreamFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(StreamFactoryInterface::class, $factory);
    }

    public function testGetUploadedFileFactory(): void
    {
        $factory = ServiceContainer::getUploadedFileFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(UploadedFileFactoryInterface::class, $factory);
    }

    public function testGetUriFactory(): void
    {
        $factory = ServiceContainer::getUriFactory();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(UriFactoryInterface::class, $factory);
    }

    public function testGetTwigHonorsOverride(): void
    {
        ServiceContainer::reset();
        $stub = self::createStub(TwigEnvironment::class);

        ServiceContainer::override(TwigEnvironment::class, $stub);

        self::assertSame($stub, ServiceContainer::getTwig());
        ServiceContainer::reset();
    }

    public function testGetCacheBuildsSiteCacheByDefault(): void
    {
        ServiceContainer::reset();
        $globals = OEGlobalsBag::getInstance();
        $hadSiteDir = $globals->has('OE_SITE_DIR');
        $siteDir = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', '/var/www/openemr/sites/default');

        try {
            self::assertInstanceOf(Psr16Cache::class, ServiceContainer::getCache());
        } finally {
            if ($hadSiteDir) {
                $globals->set('OE_SITE_DIR', $siteDir);
            } else {
                $globals->remove('OE_SITE_DIR');
            }
            ServiceContainer::reset();
        }
    }

    public function testGetCacheHonorsOverride(): void
    {
        ServiceContainer::reset();
        $cache = new Psr16Cache(new ArrayAdapter());

        ServiceContainer::override(CacheInterface::class, $cache);

        self::assertSame($cache, ServiceContainer::getCache());
        ServiceContainer::reset();
    }

    public function testGetClaimStoreBuildsSiteClaimStoreByDefault(): void
    {
        ServiceContainer::reset();
        $globals = OEGlobalsBag::getInstance();
        $hadSiteDir = $globals->has('OE_SITE_DIR');
        $siteDir = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', '/var/www/openemr/sites/default');

        try {
            $store = ServiceContainer::getClaimStore();
            self::assertSame($store, ServiceContainer::getClaimStore());
        } finally {
            if ($hadSiteDir) {
                $globals->set('OE_SITE_DIR', $siteDir);
            } else {
                $globals->remove('OE_SITE_DIR');
            }
            ServiceContainer::reset();
        }
    }

    public function testGetClaimStoreHonorsOverride(): void
    {
        ServiceContainer::reset();
        $store = self::createStub(ClaimStoreInterface::class);

        ServiceContainer::override(ClaimStoreInterface::class, $store);

        self::assertSame($store, ServiceContainer::getClaimStore());
        ServiceContainer::reset();
    }

    public function testGetGuzzle(): void
    {
        $client = ServiceContainer::getGuzzle();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(GuzzleClientInterface::class, $client);
    }

    public function testGetHttpClient(): void
    {
        $client = ServiceContainer::getHttpClient();
        // @phpstan-ignore method.alreadyNarrowedType
        $this->assertInstanceOf(ClientInterface::class, $client);
    }

    public function testGetHttpClientFallsThroughToGuzzleByDefault(): void
    {
        ServiceContainer::reset();

        self::assertSame(
            ServiceContainer::getGuzzle(),
            ServiceContainer::getHttpClient(),
            'Without an override, the PSR-18 client should be the shared Guzzle instance',
        );
        ServiceContainer::reset();
    }

    public function testGetHttpClientHonorsPsr18Override(): void
    {
        ServiceContainer::reset();
        $mock = self::createStub(ClientInterface::class);

        ServiceContainer::override(ClientInterface::class, $mock);

        self::assertSame(
            $mock,
            ServiceContainer::getHttpClient(),
            'getHttpClient() must resolve under the PSR-18 key so it can be overridden independently of getGuzzle()',
        );
        ServiceContainer::reset();
    }

    public function testPsr18OverrideDoesNotLeakIntoGuzzle(): void
    {
        ServiceContainer::reset();
        $mock = self::createStub(ClientInterface::class);

        ServiceContainer::override(ClientInterface::class, $mock);

        self::assertNotSame(
            $mock,
            ServiceContainer::getGuzzle(),
            'Overriding the PSR-18 client must not affect the Guzzle seam',
        );
        ServiceContainer::reset();
    }

    public function testGetGuzzleHonorsOverride(): void
    {
        ServiceContainer::reset();
        $mock = self::createStubForIntersectionOfInterfaces([
            GuzzleClientInterface::class,
            ClientInterface::class,
        ]);

        ServiceContainer::override(GuzzleClientInterface::class, $mock);

        self::assertSame(
            $mock,
            ServiceContainer::getGuzzle(),
            'getGuzzle() should return the overridden Guzzle client',
        );
        ServiceContainer::reset();
    }

    public function testOverrideReturnsCustomInstance(): void
    {
        ServiceContainer::reset();
        $customLogger = new NullLogger();

        ServiceContainer::override(LoggerInterface::class, $customLogger);

        $this->assertSame($customLogger, ServiceContainer::getLogger());
        ServiceContainer::reset();
    }

    public function testOverrideLastWins(): void
    {
        ServiceContainer::reset();
        $first = new NullLogger();
        $second = new NullLogger();

        ServiceContainer::override(LoggerInterface::class, $first);
        ServiceContainer::override(LoggerInterface::class, $second);

        $this->assertSame($second, ServiceContainer::getLogger());
        $this->assertNotSame($first, ServiceContainer::getLogger());
        ServiceContainer::reset();
    }

    public function testOverrideThrowsOnTypeMismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ServiceContainer::override(LoggerInterface::class, new \stdClass());
    }

    public function testGetterReturnsSameInstanceOnRepeatedCalls(): void
    {
        ServiceContainer::reset();

        $first = ServiceContainer::getClock();
        $second = ServiceContainer::getClock();

        self::assertSame($first, $second);
        ServiceContainer::reset();
    }

    public function testResetClearsCachedInstances(): void
    {
        ServiceContainer::reset();

        $before = ServiceContainer::getClock();
        ServiceContainer::reset();
        $after = ServiceContainer::getClock();

        self::assertNotSame($before, $after);
    }

    public function testResolvingInstallCommandDoesNotOverwriteSiteDirForAuditLogger(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $hadSiteDir = $bag->has('OE_SITE_DIR');
        $prevSiteDir = $hadSiteDir ? $bag->get('OE_SITE_DIR') : null;
        $hadEnv = array_key_exists('OPENEMR_SITE', $_ENV);
        $prevEnv = $hadEnv ? $_ENV['OPENEMR_SITE'] : null;
        $prevGetenv = getenv('OPENEMR_SITE');

        try {
            $bag->remove('OE_SITE_DIR');
            $_ENV['OPENEMR_SITE'] = 'second';
            putenv('OPENEMR_SITE=second');

            $builder = new Builder();
            $builder->addDirectory(__DIR__ . '/../../../../config');
            $container = $builder->build();
            $container->get(InstallCommand::class);

            self::assertSame('', $bag->getString('OE_SITE_DIR'));
            self::assertSame(
                dirname(__DIR__, 4) . '/sites/second',
                EventAuditLogger::resolveSiteDir($bag),
            );
        } finally {
            if ($hadSiteDir) {
                $bag->set('OE_SITE_DIR', $prevSiteDir);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            if ($hadEnv) {
                $_ENV['OPENEMR_SITE'] = $prevEnv;
            } else {
                unset($_ENV['OPENEMR_SITE']);
            }
            if ($prevGetenv === false) {
                putenv('OPENEMR_SITE');
            } else {
                putenv('OPENEMR_SITE=' . $prevGetenv);
            }
        }
    }
}
