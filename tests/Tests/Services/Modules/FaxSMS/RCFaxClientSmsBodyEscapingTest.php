<?php

/**
 * The RingCentral SMS inbox renders inbound message bodies as text, never as HTML.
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
use OpenEMR\Common\Utils\Json;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\Http\ApiResponse;
use RingCentral\SDK\Platform\Platform;
use Symfony\Component\HttpFoundation\Request;

final class RCFaxClientSmsBodyEscapingTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    private const CONTENT_URI = 'https://media.ringcentral.com/restapi/v1.0/account/1/extension/2/message-store/7/content/5';

    /** An SMS body an outside sender controls, split over two lines. */
    private const BODY = '<img src=x onerror="alert(1)">' . PHP_EOL . 'second line';

    private const ESCAPED_BODY = '&lt;img src=x onerror="alert(1)"&gt;<br />' . PHP_EOL . 'second line';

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

    public function testGetPendingEscapesAnInboundSmsBody(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('get')->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
            '/restapi/v1.0/account/~/extension/~/message-store' => $this->jsonResponse((object) [
                'records' => [$this->inboundSms()],
            ]),
            self::CONTENT_URI => $this->textResponse(self::BODY),
            default => self::fail("Unexpected request to {$url}"),
        });
        $client = $this->client(['datefrom' => '2026-03-01', 'dateto' => '2026-03-02', 'type' => 'sms'], $platform);

        $json = $client->getPending();
        $this->assertIsString($json);
        $rows = Json::decode($json);

        $this->assertIsArray($rows);
        $this->assertIsString($rows[0]);
        $this->assertIsString($rows[2]);
        $this->assertStringContainsString(self::ESCAPED_BODY, $rows[0]);
        $this->assertStringNotContainsString('<img', $rows[0]);
        $this->assertStringContainsString(self::ESCAPED_BODY, $rows[2]);
        $this->assertStringNotContainsString('<img', $rows[2]);
    }

    public function testGetPendingHidesTheRingCentralErrorFromTheRow(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('get')->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
            '/restapi/v1.0/account/~/extension/~/message-store' => $this->jsonResponse((object) [
                'records' => [$this->inboundSms()],
            ]),
            self::CONTENT_URI => throw new ApiException(null, new \RuntimeException('internal RingCentral detail', 500)),
            default => self::fail("Unexpected request to {$url}"),
        });
        $client = $this->client(['datefrom' => '2026-03-01', 'dateto' => '2026-03-02', 'type' => 'sms'], $platform);

        $json = $client->getPending();
        $this->assertIsString($json);
        $rows = Json::decode($json);

        $this->assertIsArray($rows);
        $this->assertIsString($rows[0]);
        $this->assertStringContainsString('Text retrieval error. Click show message', $rows[0]);
        $this->assertStringNotContainsString('internal RingCentral detail', $rows[0]);
    }

    public function testFetchTextMessageEscapesTheSmsBody(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('loggedIn')->willReturn(true);
        $platform->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
                '/account/~/extension/~/message-store/7' => $this->textResponse(Json::encode($this->inboundSms())),
                self::CONTENT_URI => $this->textResponse(self::BODY),
                default => self::fail("Unexpected request to {$url}"),
            });
        $client = $this->client(['id' => '5', 'messageId' => '7'], $platform);

        $this->assertSame(self::ESCAPED_BODY, Json::decode($client->fetchTextMessage()));
    }

    private function inboundSms(): \stdClass
    {
        return (object) [
            'id' => 7,
            'type' => 'SMS',
            'direction' => 'Inbound',
            'readStatus' => 'Unread',
            'messageStatus' => 'Received',
            'creationTime' => '2026-03-01T12:00:00.000Z',
            'lastModifiedTime' => '2026-03-01T12:00:00.000Z',
            'from' => (object) ['phoneNumber' => '+15550100199'],
            'to' => [(object) ['phoneNumber' => '+15550100100']],
            'attachments' => [(object) ['id' => 5, 'uri' => self::CONTENT_URI]],
        ];
    }

    /**
     * Build a client whose RingCentral session is already authenticated.
     *
     * @param array<string, string> $post
     */
    private function client(array $post, Platform $platform): RCFaxClient&MockObject
    {
        $client = $this->getMockBuilder(RCFaxClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $client->credentials = [];
        // Point the auth cache at a directory that does not exist, so no
        // platform.json on the host can reach the uninitialized crypto service.
        $client->cacheDir = sys_get_temp_dir() . '/' . uniqid('rcfax-test-', true);
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($client, Request::create('/', 'POST', $post));
        $this->initialize($client, 'platform', $platform);
        return $client;
    }

    private function jsonResponse(object $json): ApiResponse&MockObject
    {
        $response = $this->createMock(ApiResponse::class);
        $response->method('json')->willReturn($json);
        return $response;
    }

    private function textResponse(string $text): ApiResponse&MockObject
    {
        $response = $this->createMock(ApiResponse::class);
        $response->method('text')->willReturn($text);
        return $response;
    }

    /**
     * Set a property the disabled constructor would have set.
     */
    private function initialize(RCFaxClient $client, string $property, mixed $value): void
    {
        \Closure::bind(function () use ($property, $value): void {
            $this->{$property} = $value;
        }, $client, RCFaxClient::class)();
    }
}
