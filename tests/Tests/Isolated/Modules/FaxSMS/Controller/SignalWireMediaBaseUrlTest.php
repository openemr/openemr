<?php

/**
 * Isolated tests for the address SignalWire fetches outbound fax media from.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\Controller;

use Composer\Autoload\ClassLoader;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\SignalWireClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

final class SignalWireMediaBaseUrlTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'OpenEMR\\Modules\\FaxSMS\\',
            dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-faxsms/src/'
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function requestProvider(): array
    {
        return [
            'root install over https' => ['https://clinic.example.org/interface/main.php', '', 'https://clinic.example.org'],
            'subdirectory install' => ['https://clinic.example.org/openemr/interface/main.php', '/openemr', 'https://clinic.example.org/openemr'],
            'plain http' => ['http://clinic.example.org/interface/main.php', '', 'http://clinic.example.org'],
            'non-default port' => ['https://clinic.example.org:8443/interface/main.php', '', 'https://clinic.example.org:8443'],
        ];
    }

    #[DataProvider('requestProvider')]
    public function testBuildsTheUrlFromTheRequestHostAndWebRoot(string $uri, string $webRoot, string $expected): void
    {
        $client = $this->clientFor(Request::create($uri));

        $this->assertSame($expected, $client->mediaBaseUrl($webRoot));
    }

    public function testReturnsNullWhenTheRequestHasNoHost(): void
    {
        // A cron run builds its request from an empty $_SERVER.
        $client = $this->clientFor(new Request());

        $this->assertNull($client->mediaBaseUrl('/openemr'));
    }

    private function clientFor(Request $request): SignalWireClient
    {
        // The constructor loads credentials from the database and dispatches
        // the request, so build the client without it and set only the request.
        $client = (new ReflectionClass(SignalWireClient::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AppDispatch::class, 'request'))->setValue($client, $request);
        return $client;
    }
}
