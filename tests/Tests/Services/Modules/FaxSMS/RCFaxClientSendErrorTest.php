<?php

/**
 * A failed RingCentral fax send shows the user a generic message and logs the provider's error.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use OpenEMR\Modules\FaxSMS\Exception\FaxException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\Http\MultipartBuilder;
use RingCentral\SDK\Platform\Auth;
use RingCentral\SDK\Platform\Platform;
use RingCentral\SDK\SDK;
use Symfony\Component\HttpFoundation\Request;

final class RCFaxClientSendErrorTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** Provider detail that must reach the log and never the user. */
    private const DETAIL = 'internal RingCentral detail';

    private string $cacheDir;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            // @codeCoverageIgnoreStart
            // Defensive — PHPUnit always runs under Composer's autoloader, so
            // there is always a registered ClassLoader in CI.
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
            // @codeCoverageIgnoreEnd
        }
        $loader->addPsr4('OpenEMR\\Modules\\FaxSMS\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir() . '/' . uniqid('rcfax-send-test-', true);
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        $cache = $this->cacheDir . '/platform.json';
        if (is_file($cache)) {
            unlink($cache);
        }
        rmdir($this->cacheDir);
        parent::tearDown();
    }

    public function testARejectedFaxHidesTheProviderErrorAndLogsIt(): void
    {
        $apiError = new ApiException(null, new \RuntimeException(self::DETAIL, 500));
        $platform = $this->createMock(Platform::class);
        $platform->method('sendRequest')->willThrowException($apiError);
        $platform->expects($this->never())->method('login');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('RingCentral fax send failed', ['exception' => $apiError]);

        $thrown = $this->sendAndCatch($this->client($platform, $logger));

        $this->assertSame('The fax service reported an error, so the fax may not have been sent. Check the fax service before sending it again. See the system log for details.', $thrown->getMessage());
        $this->assertSame($apiError, $thrown->getPrevious());
    }

    public function testAnExpiredSessionIsRenewedAndTheUserIsAskedToStartOver(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('sendRequest')
            ->willThrowException($this->expiredSession());
        $platform->expects($this->once())->method('login');
        $platform->method('loggedIn')->willReturn(true);
        $auth = $this->createStub(Auth::class);
        $auth->method('data')->willReturn(['access_token' => 'renewed']);
        $platform->method('auth')->willReturn($auth);

        $thrown = $this->sendAndCatch($this->client($platform, $this->createStub(LoggerInterface::class)));

        $this->assertSame(
            'The fax service session expired and was renewed, but the fax was not sent. Close this window and start the fax again.',
            $thrown->getMessage()
        );
        $this->assertFileExists($this->cacheDir . '/platform.json');
    }

    public function testAFailedRenewalHidesTheProviderErrorAndLogsIt(): void
    {
        $loginError = new ApiException(null, new \RuntimeException(self::DETAIL, 401));
        $platform = $this->createStub(Platform::class);
        $platform->method('sendRequest')
            ->willThrowException($this->expiredSession());
        $platform->method('login')->willThrowException($loginError);
        $logger = $this->createStub(LoggerInterface::class);
        $logged = [];
        $logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
            $logged[$message] = $context['exception'] ?? null;
        });

        $thrown = $this->sendAndCatch($this->client($platform, $logger));

        $this->assertSame(
            'The fax service session expired and could not be renewed. Check the fax service credentials.',
            $thrown->getMessage()
        );
        $this->assertStringNotContainsString(self::DETAIL, $thrown->getMessage());
        $this->assertSame($loginError, $logged['RingCentral re-authentication failed'] ?? null);
    }

    private function sendAndCatch(RCFaxClient $client): FaxException
    {
        $send = new \ReflectionMethod(RCFaxClient::class, 'sendFaxRequest');
        try {
            $send->invoke($client, '5550100199', "%PDF-1.4\n", 'fax.pdf', 'No Comment', 'Recipient');
        } catch (FaxException $e) {
            return $e;
        }
        self::fail('sendFaxRequest() did not throw a FaxException.');
    }

    private function expiredSession(): ApiException
    {
        return new ApiException(null, new \RuntimeException('invalid_grant', 400));
    }

    private function client(Platform $platform, LoggerInterface $logger): RCFaxClient
    {
        $client = (new \ReflectionClass(RCFaxClient::class))->newInstanceWithoutConstructor();
        $sdk = $this->createStub(SDK::class);
        $sdk->method('createMultipartBuilder')->willReturn(new MultipartBuilder());
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('encryptForFilesystem')->willReturn('encrypted');
        $client->credentials = ['jwt' => 'test-jwt'];
        $client->cacheDir = $this->cacheDir;
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($client, Request::create('/', 'POST'));
        $this->initialize($client, 'platform', $platform);
        $this->initialize($client, 'rcsdk', $sdk);
        $this->initialize($client, 'crypto', $crypto);
        $this->initialize($client, 'logger', $logger);
        return $client;
    }

    /**
     * Set a property the skipped constructor would have set.
     */
    private function initialize(RCFaxClient $client, string $property, mixed $value): void
    {
        (new \ReflectionProperty(RCFaxClient::class, $property))->setValue($client, $value);
    }
}
