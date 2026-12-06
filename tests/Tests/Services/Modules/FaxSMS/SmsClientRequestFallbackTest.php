<?php

/**
 * Twilio and Clickatell sendSMS() read the posted fields only for the routed
 * action, never when a caller passes its own values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\ClickatellSMSClient;
use OpenEMR\Modules\FaxSMS\Controller\TwilioSMSClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SmsClientRequestFallbackTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    private const NO_RECIPIENT = 'Error: no recipient phone number.';

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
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

    /**
     * @return iterable<string, array{class-string<AppDispatch>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function clients(): iterable
    {
        yield 'Twilio' => [TwilioSMSClient::class];
        yield 'Clickatell' => [ClickatellSMSClient::class];
    }

    /**
     * @param class-string<AppDispatch> $class
     */
    #[DataProvider('clients')]
    public function testACallerWithNoRecipientIgnoresThePostedPhone(string $class): void
    {
        $client = $this->client($class, ['phone' => '+12024561111', 'comments' => 'Posted text.']);

        $this->assertSame(self::NO_RECIPIENT, $client->sendSMS('', '', 'Your link.', ''));
    }

    /**
     * @param class-string<AppDispatch> $class
     */
    #[DataProvider('clients')]
    public function testTheRouteWithNoPostedPhoneIsRejected(string $class): void
    {
        $client = $this->client($class, ['comments' => 'Posted text.']);

        $this->assertSame(self::NO_RECIPIENT, $client->sendSMS());
    }

    public function testClickatellWithoutCredentialsSendsNothing(): void
    {
        $client = $this->client(ClickatellSMSClient::class, []);

        $this->assertSame(
            'Error: Clickatell credentials are not set up.',
            $client->sendSMS('+12024561111', '', 'Your link.', '')
        );
    }

    /**
     * Build a client with the given posted fields and no vendor session.
     *
     * @param class-string<AppDispatch> $class
     * @param array<string, string> $post
     */
    private function client(string $class, array $post): TwilioSMSClient|ClickatellSMSClient
    {
        $client = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $this->assertTrue($client instanceof TwilioSMSClient || $client instanceof ClickatellSMSClient);
        (new \ReflectionProperty($class, 'request'))->setValue($client, Request::create('/', 'POST', $post));
        return $client;
    }
}
