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
use OpenEMR\Modules\FaxSMS\Controller\FarazSMSClient;
use OpenEMR\Modules\FaxSMS\Controller\TwilioSMSClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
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
        yield 'Faraz SMS' => [FarazSMSClient::class];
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

    /**
     * @return iterable<string, array{class-string<AppDispatch>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableRecipients(): iterable
    {
        yield 'Twilio' => [TwilioSMSClient::class, 'n/a'];
        yield 'Clickatell' => [ClickatellSMSClient::class, '( )'];
        yield 'Faraz SMS' => [FarazSMSClient::class, '( )'];
    }

    /**
     * @param class-string<AppDispatch> $class
     */
    #[DataProvider('unusableRecipients')]
    public function testARecipientThatFormatsToNothingIsRejected(string $class, string $toPhone): void
    {
        $client = $this->client($class, []);

        $this->assertSame(self::NO_RECIPIENT, $client->sendSMS($toPhone, '', 'Your link.', ''));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableCredentials(): iterable
    {
        yield 'none loaded' => [[]];
        yield 'empty defaults' => [['appKey' => '', 'phone' => '']];
        yield 'empty key' => [['appKey' => '', 'phone' => '12024560000']];
        yield 'empty sender' => [['appKey' => 'saved-key', 'phone' => '']];
    }

    /**
     * @param array<string, string> $credentials
     */
    #[DataProvider('unusableCredentials')]
    public function testClickatellWithoutCredentialsSendsNothing(array $credentials): void
    {
        $client = $this->clickatell($credentials);
        $client->expects($this->never())->method('fetchUrl');

        $this->assertSame(
            'Error: Clickatell credentials are not set up.',
            $client->sendSMS('+12024561111', '', 'Your link.', '')
        );
    }

    public function testClickatellSendsWithTheSavedCredentials(): void
    {
        $client = $this->clickatell(['appKey' => 'saved-key', 'phone' => '12024560000']);
        $client->expects($this->once())
            ->method('fetchUrl')
            ->with('https://platform.clickatell.com/messages/http/send?apiKey=saved-key'
                . '&to=12024561111&from=12024560000&content=Your%20link.')
            ->willReturn('{"responseCode":202,"messages":[{"accepted":true}]}');

        $this->assertSame('Message Sent', $client->sendSMS('+12024561111', '', 'Your link.', ''));
    }

    public function testClickatellReportsAFailedRequest(): void
    {
        $client = $this->clickatell(['appKey' => 'saved-key', 'phone' => '12024560000']);
        $client->method('fetchUrl')->willReturn(null);

        $this->assertSame(
            'Error: could not reach Clickatell.',
            $client->sendSMS('+12024561111', '', 'Your link.', '')
        );
    }

    /**
     * Build a Clickatell client that loads the given saved credentials and
     * never reaches the network.
     *
     * @param array<string, string> $credentials
     */
    private function clickatell(array $credentials): ClickatellSMSClient&MockObject
    {
        $client = $this->getMockBuilder(ClickatellSMSClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate', 'getCredentials', 'fetchUrl'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $client->method('getCredentials')->willReturn($credentials);
        (new \ReflectionProperty(ClickatellSMSClient::class, 'request'))->setValue($client, Request::create('/', 'POST'));
        return $client;
    }

    /**
     * Build a client with the given posted fields and no vendor session.
     *
     * @param class-string<AppDispatch> $class
     * @param array<string, string> $post
     */
    private function client(string $class, array $post): TwilioSMSClient|ClickatellSMSClient|FarazSMSClient
    {
        $client = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $this->assertTrue(
            $client instanceof TwilioSMSClient
            || $client instanceof ClickatellSMSClient
            || $client instanceof FarazSMSClient
        );
        (new \ReflectionProperty($class, 'request'))->setValue($client, Request::create('/', 'POST', $post));
        return $client;
    }
}
