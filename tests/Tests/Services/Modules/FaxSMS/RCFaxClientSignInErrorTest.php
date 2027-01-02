<?php

/**
 * A failed RingCentral sign-in shows the user a generic message, not the provider's error.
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
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use PHPUnit\Framework\TestCase;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\Platform\Platform;

final class RCFaxClientSignInErrorTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** Provider detail that must never reach the user. */
    private const DETAIL = 'internal RingCentral detail';

    /** The "Error: " prefix is how the reminder runner and the contact dialog spot a failure. */
    private const GENERIC = 'Error: Could not sign in to the fax service. See the system log for details.';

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
        $this->cacheDir = sys_get_temp_dir() . '/' . uniqid('rcfax-signin-test-', true);
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        rmdir($this->cacheDir);
        parent::tearDown();
    }

    public function testARejectedJwtLoginHidesTheProviderError(): void
    {
        $platform = $this->createStub(Platform::class);
        $platform->method('loggedIn')->willReturn(false);
        $platform->method('login')
            ->willThrowException(new ApiException(null, new \RuntimeException(self::DETAIL, 400)));

        $this->assertSame(self::GENERIC, $this->signIn($platform));
    }

    public function testANonJsonLoginResponseGivesTheSignInError(): void
    {
        // The SDK throws a plain \Exception when the token response is not JSON.
        $platform = $this->createStub(Platform::class);
        $platform->method('loggedIn')->willReturn(false);
        $platform->method('login')->willThrowException(new \Exception(self::DETAIL));

        $this->assertSame(self::GENERIC, $this->signIn($platform));
    }

    public function testADefectDuringLoginPropagates(): void
    {
        $platform = $this->createStub(Platform::class);
        $platform->method('loggedIn')->willReturn(false);
        $platform->method('login')->willThrowException(new \TypeError(self::DETAIL));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage(self::DETAIL);
        $this->signIn($platform);
    }

    public function testAFailedSessionCheckHidesTheProviderError(): void
    {
        $platform = $this->createStub(Platform::class);
        $platform->method('loggedIn')
            ->willThrowException(new ApiException(null, new \RuntimeException(self::DETAIL, 500)));

        $this->assertSame(self::GENERIC, $this->signIn($platform));
    }

    private function signIn(Platform $platform): mixed
    {
        $client = (new \ReflectionClass(RCFaxClient::class))->newInstanceWithoutConstructor();
        $client->credentials = ['jwt' => 'test-jwt'];
        $client->cacheDir = $this->cacheDir;
        (new \ReflectionProperty(RCFaxClient::class, 'platform'))->setValue($client, $platform);
        return (new \ReflectionMethod(RCFaxClient::class, 'authenticateRingCentral'))->invoke($client);
    }
}
