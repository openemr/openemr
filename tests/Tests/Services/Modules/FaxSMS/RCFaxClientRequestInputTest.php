<?php

/**
 * RingCentral client actions read their input from the POST body of the
 * injected request, not from the query string or the superglobals.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RingCentral\SDK\Http\ApiResponse;
use RingCentral\SDK\Platform\Platform;
use Symfony\Component\HttpFoundation\Request;

final class RCFaxClientRequestInputTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** Marks the notification_log fixture row so tearDown can find it. */
    private const LOG_MESSAGE = 'rcfax-request-input-test';

    /** A valid US number, so formatPhone() accepts it. */
    private const TO_PHONE = '+12024561111';
    private const FROM_PHONE = '+12024561414';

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

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `notification_log` WHERE `message` = ?',
            [self::LOG_MESSAGE]
        );
        parent::tearDown();
    }

    public function testFetchTextMessageNeedsBothIdAndUri(): void
    {
        $client = $this->client(['id' => '5']);

        $this->assertSame('Missing id or uri parameters.', $client->fetchTextMessage());
    }

    public function testFetchTextMessageIgnoresTheQueryString(): void
    {
        $client = $this->client([], '/?id=5&uri=%2Frestapi%2Fv1.0%2Fmessage');

        $this->assertSame('Missing id or uri parameters.', $client->fetchTextMessage());
    }

    public function testGetUserLooksUpThePostedUid(): void
    {
        $user = QueryUtils::fetchRecords(
            'SELECT `id`, `fname`, `lname`, `fax` FROM `users` WHERE `username` = ?',
            ['admin']
        );
        $this->assertCount(1, $user);
        $id = $user[0]['id'];
        $this->assertTrue(is_int($id) || is_string($id));
        $client = $this->client(['uid' => (string) $id]);

        $this->assertSame(
            [$user[0]['fname'], $user[0]['lname'], $user[0]['fax']],
            Json::decode($client->getUser())
        );
    }

    public function testGetNotificationLogFiltersByThePostedDates(): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `notification_log`
            (
                `pid`,
                `pc_eid`,
                `sms_gateway_type`,
                `smsgateway_info`,
                `message`,
                `email_sender`,
                `email_subject`,
                `type`,
                `patient_info`,
                `pc_eventDate`,
                `pc_endDate`,
                `pc_startTime`,
                `pc_endTime`,
                `dSentDateTime`
            )
            VALUES (
                0,
                7,
                '',
                '',
                ?,
                '',
                '',
                'SMS',
                'Fax|||Test',
                '2026-03-02',
                '2026-03-02',
                '09:00:00',
                '09:30:00',
                '2026-03-02 10:00:00'
            )
            SQL,
            [self::LOG_MESSAGE]
        );

        $inRange = $this->client(['datefrom' => '2026-03-02 00:00:01', 'dateto' => '2026-03-02 23:59:59']);
        $outOfRange = $this->client(['datefrom' => '2026-03-03 00:00:01', 'dateto' => '2026-03-03 23:59:59']);

        $this->assertStringContainsString(self::LOG_MESSAGE, $inRange->getNotificationLog());
        $this->assertStringNotContainsString(self::LOG_MESSAGE, $outOfRange->getNotificationLog());
    }

    public function testGetStoredDocFetchesThePostedUri(): void
    {
        $docUri = '/restapi/v1.0/account/~/extension/~/message-store/1/content/2';
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getHeader')->with('Content-Type')->willReturn(['application/pdf']);
        $apiResponse = $this->createMock(ApiResponse::class);
        $apiResponse->method('response')->willReturn($httpResponse);
        $apiResponse->method('raw')->willReturn('%PDF-1.4');
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())->method('get')->with($docUri)->willReturn($apiResponse);
        $client = $this->client(['docuri' => $docUri], platform: $platform);

        $this->assertSame(
            'data:application/pdf;base64,' . rawurlencode(base64_encode('%PDF-1.4')),
            $client->getStoredDoc()
        );
    }

    public function testGetCallLogsQueriesThePostedDates(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())
            ->method('get')
            ->with('/account/~/extension/~/call-log', [
                'dateFrom' => '2026-03-01T00:00:00.000Z',
                'dateTo' => '2026-03-02T23:59:59.000Z',
                'perPage' => 500,
                'page' => 1,
            ])
            ->willReturn($this->jsonResponse((object) ['records' => []]));
        $client = $this->client(['datefrom' => '2026-03-01', 'dateto' => '2026-03-02'], platform: $platform);

        $this->assertSame('', $client->getCallLogs());
    }

    public function testGetPendingQueriesThePostedTypeAndDates(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())
            ->method('get')
            ->with('/restapi/v1.0/account/~/extension/~/message-store', [
                'messageType' => 'SMS',
                'dateFrom' => '2026-03-01T00:00:01.000Z',
                'dateTo' => '2026-03-02T23:59:59.000Z',
                'perPage' => 100,
                'page' => 1,
            ])
            ->willReturn($this->jsonResponse((object) ['records' => []]));
        $client = $this->client(
            ['datefrom' => '2026-03-01', 'dateto' => '2026-03-02', 'type' => 'SMS'],
            '/?type=fax',
            $platform
        );

        $this->assertSame(['', '', ''], Json::decode($this->pending($client)));
    }

    public function testGetPendingIgnoresATypeInTheQueryString(): void
    {
        $client = $this->client(['datefrom' => '2026-03-01', 'dateto' => '2026-03-02'], '/?type=sms');

        $result = Json::decode($this->pending($client));

        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testSendSmsSendsThePostedMessage(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())
            ->method('post')
            ->with('/account/~/extension/~/sms', [
                'from' => ['phoneNumber' => self::FROM_PHONE],
                'to' => [['phoneNumber' => self::TO_PHONE]],
                'text' => 'Your fax arrived.',
            ]);
        $client = $this->client(
            ['phone' => self::TO_PHONE, 'from' => self::FROM_PHONE, 'comments' => 'Your fax arrived.'],
            platform: $platform
        );

        $this->assertTrue($client->sendSMS());
    }

    public function testSendSmsFromACallerIgnoresThePostedFields(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('post');
        $client = $this->client(
            ['phone' => self::TO_PHONE, 'from' => self::FROM_PHONE, 'comments' => 'Posted text.'],
            platform: $platform
        );

        $this->assertSame('Error: no recipient phone number.', $client->sendSMS('', '', 'Your link.', ''));
    }

    public function testSendSmsFromACallerWithANullRecipientIsRejected(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('post');
        $client = $this->client(['phone' => self::TO_PHONE], platform: $platform);

        $this->assertSame('Error: no recipient phone number.', $client->sendSMS(null, '', 'Your link.', ''));
    }

    public function testSendSmsFromACallerSendsFromTheConfiguredNumber(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())
            ->method('post')
            ->with('/account/~/extension/~/sms', [
                'from' => ['phoneNumber' => self::FROM_PHONE],
                'to' => [['phoneNumber' => self::TO_PHONE]],
                'text' => 'Your link.',
            ]);
        $client = $this->client(['from' => '+12024560000'], platform: $platform);
        $client->credentials = ['smsNumber' => self::FROM_PHONE];

        $this->assertTrue($client->sendSMS(self::TO_PHONE, '', 'Your link.', ''));
    }

    public function testSendSmsToAnUnparseableRecipientIsRejected(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('post');
        $client = $this->client([], platform: $platform);
        $client->credentials = ['smsNumber' => self::FROM_PHONE];

        $this->assertSame('Error: no recipient phone number.', $client->sendSMS('n/a', '', 'Your link.', ''));
    }

    public function testSendSmsWithNoSenderNumberReportsAnError(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('post');
        $client = $this->client([], platform: $platform);

        $this->assertSame(
            'Error: no SMS sender number is set up.',
            $client->sendSMS(self::TO_PHONE, '', 'Your link.', '')
        );
    }

    /**
     * Build a client whose RingCentral session is already authenticated.
     *
     * @param array<string, string> $post
     */
    private function client(array $post, string $uri = '/', ?Platform $platform = null): RCFaxClient&MockObject
    {
        $client = $this->getMockBuilder(RCFaxClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $client->credentials = [];
        $this->initialize($client, 'request', Request::create($uri, 'POST', $post));
        $this->initialize($client, 'platform', $platform ?? $this->createMock(Platform::class));
        return $client;
    }

    private function pending(RCFaxClient $client): string
    {
        $json = $client->getPending();
        $this->assertIsString($json);
        return $json;
    }

    private function jsonResponse(object $json): ApiResponse&MockObject
    {
        $response = $this->createMock(ApiResponse::class);
        $response->method('json')->willReturn($json);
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
