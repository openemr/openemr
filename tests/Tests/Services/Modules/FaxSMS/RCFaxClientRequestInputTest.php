<?php

/**
 * RingCentral client actions read their input from the POST body of the
 * injected request, not from the query string or the superglobals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026-2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RingCentral\SDK\Http\ApiException;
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

    /** A destination outside RingCentral that must never receive a request. */
    private const FOREIGN_URI = 'http://127.0.0.1:18081/internal';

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

    public function testFetchTextMessageNeedsBothIdAndMessageId(): void
    {
        $client = $this->client(['id' => '5', 'uri' => self::FOREIGN_URI]);

        $this->assertSame(['error' => 'Missing id or messageId parameters.'], Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageIgnoresTheQueryString(): void
    {
        $client = $this->client([], '/?id=5&messageId=7');

        $this->assertSame(['error' => 'Missing id or messageId parameters.'], Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageRejectsAMessageIdThatIsNotNumeric(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('get');
        $client = $this->client(['id' => '5', 'messageId' => self::FOREIGN_URI], platform: $platform);

        $this->assertSame(['error' => 'Invalid messageId parameter.'], Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageLogsAnAuthFailureAndHidesTheReason(): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('loggedIn')->willThrowException(new \RuntimeException('Token expired'));
        $platform->expects($this->never())->method('get');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            // The sign-in logs the exception itself and returns a generic message.
            ->with('RingCentral authentication failed', ['result' => 'Error: Could not sign in to the fax service. See the system log for details.']);
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform, logger: $logger);

        $this->assertSame(['error' => 'Authentication failed.'], Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageFetchesTheUriRingCentralReturns(): void
    {
        $contentUri = 'https://media.ringcentral.com/restapi/v1.0/account/1/extension/2/message-store/7/content/5';
        $platform = $this->loggedInPlatform();
        $platform->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
                '/account/~/extension/~/message-store/7' => $this->smsRecord([
                    ['id' => 4, 'uri' => 'https://media.ringcentral.com/other', 'contentType' => 'text/plain'],
                    ['id' => 5, 'uri' => $contentUri, 'contentType' => 'text/plain'],
                ]),
                $contentUri => $this->textResponse('See you at 3.'),
                default => self::fail("Unexpected request to {$url}"),
            });
        $client = $this->client(['id' => '5', 'messageId' => '7', 'uri' => self::FOREIGN_URI], platform: $platform);

        $this->assertSame('See you at 3.', Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageLogsAFailedFetchAndHidesTheReason(): void
    {
        $failure = new ApiException(null, new \RuntimeException('upstream detail'));
        $platform = $this->loggedInPlatform();
        $platform->method('get')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('RingCentral SMS fetch failed', ['exception' => $failure]);
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform, logger: $logger);

        $result = Json::decode($client->fetchTextMessage());

        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertIsString($result['error']);
        $this->assertStringNotContainsString('upstream detail', $result['error']);
    }

    public function testFetchTextMessageReportsAnAttachmentTheMessageDoesNotHave(): void
    {
        $platform = $this->loggedInPlatform();
        $platform->expects($this->once())
            ->method('get')
            ->with('/account/~/extension/~/message-store/7')
            ->willReturn($this->smsRecord([['id' => 4, 'uri' => self::FOREIGN_URI]]));
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform);

        $this->assertSame(
            ['error' => 'Message not found. It may have been deleted or does not exist.'],
            Json::decode($client->fetchTextMessage()),
        );
    }

    /**
     * @param array<string, mixed> $record
     */
    #[DataProvider('notAnSmsTextProvider')]
    public function testFetchTextMessageOnlyFetchesSmsText(array $record): void
    {
        $platform = $this->loggedInPlatform();
        $platform->expects($this->once())
            ->method('get')
            ->with('/account/~/extension/~/message-store/7')
            ->willReturn($this->textResponse(Json::encode($record)));
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform);

        $this->assertSame(
            ['error' => 'Message not found. It may have been deleted or does not exist.'],
            Json::decode($client->fetchTextMessage()),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notAnSmsTextProvider(): array
    {
        $attachment = ['id' => 5, 'uri' => 'https://media.ringcentral.com/content/5'];
        return [
            'fax' => [['type' => 'Fax', 'attachments' => [$attachment + ['contentType' => 'application/pdf']]]],
            'voicemail' => [['type' => 'VoiceMail', 'attachments' => [$attachment + ['contentType' => 'audio/x-wav']]]],
            'mms image' => [['type' => 'SMS', 'attachments' => [$attachment + ['contentType' => 'image/jpeg']]]],
            'no attachments' => [['type' => 'SMS']],
        ];
    }

    public function testFetchTextMessageTreatsAMissingContentTypeAsText(): void
    {
        $contentUri = 'https://media.ringcentral.com/content/5';
        $platform = $this->loggedInPlatform();
        $platform->method('get')
            ->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
                '/account/~/extension/~/message-store/7' => $this->smsRecord([['id' => '5', 'uri' => $contentUri]]),
                $contentUri => $this->textResponse('On my way.'),
                default => self::fail("Unexpected request to {$url}"),
            });
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform);

        $this->assertSame('On my way.', Json::decode($client->fetchTextMessage()));
    }

    public function testFetchTextMessageSubstitutesInvalidUtf8(): void
    {
        $contentUri = 'https://media.ringcentral.com/content/5';
        $platform = $this->loggedInPlatform();
        $platform->method('get')
            ->willReturnCallback(fn (string $url): ApiResponse => match ($url) {
                '/account/~/extension/~/message-store/7' => $this->smsRecord([['id' => 5, 'uri' => $contentUri]]),
                $contentUri => $this->textResponse('caf' . chr(0xE9)),
                default => self::fail("Unexpected request to {$url}"),
            });
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform);

        $this->assertSame('caf?', Json::decode($client->fetchTextMessage()));
    }

    #[DataProvider('malformedRecordProvider')]
    public function testFetchTextMessageLogsAMalformedRecordAndAnswersWithJson(string $body): void
    {
        $platform = $this->loggedInPlatform();
        $platform->expects($this->once())->method('get')->willReturn($this->textResponse($body));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform, logger: $logger);

        $this->assertSame(['error' => 'Text retrieval error.'], Json::decode($client->fetchTextMessage()));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedRecordProvider(): array
    {
        return [
            'html error page' => ['<html><body>Service Unavailable</body></html>'],
            'json scalar' => ['"not a record"'],
        ];
    }

    #[DataProvider('apiStatusProvider')]
    public function testFetchTextMessageNamesTheApiFailure(int $status, string $error): void
    {
        $platform = $this->loggedInPlatform();
        $platform->method('get')->willThrowException(new ApiException(null, new \RuntimeException('upstream', $status)));
        $client = $this->client(['id' => '5', 'messageId' => '7'], platform: $platform);

        $this->assertSame(['error' => $error], Json::decode($client->fetchTextMessage()));
    }

    /**
     * @return array<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function apiStatusProvider(): array
    {
        return [
            'forbidden' => [403, 'Access denied. Please check your permissions.'],
            'not found' => [404, 'Message not found. It may have been deleted or does not exist.'],
            'rate limited' => [429, 'Rate limit exceeded. Please try again after 30 seconds.'],
            'server error' => [500, 'Text retrieval error.'],
        ];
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
    private function client(
        array $post,
        string $uri = '/',
        ?Platform $platform = null,
        ?LoggerInterface $logger = null,
    ): RCFaxClient&MockObject {
        $client = $this->getMockBuilder(RCFaxClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $client->credentials = [];
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($client, Request::create($uri, 'POST', $post));
        $this->initialize($client, 'platform', $platform ?? $this->createMock(Platform::class));
        $this->initialize($client, 'logger', $logger ?? $this->createStub(LoggerInterface::class));
        return $client;
    }

    private function pending(RCFaxClient $client): string
    {
        $json = $client->getPending();
        $this->assertIsString($json);
        return $json;
    }

    private function loggedInPlatform(): Platform&MockObject
    {
        $platform = $this->createMock(Platform::class);
        $platform->method('loggedIn')->willReturn(true);
        return $platform;
    }

    private function textResponse(string $text): ApiResponse&MockObject
    {
        $response = $this->createMock(ApiResponse::class);
        $response->method('text')->willReturn($text);
        return $response;
    }

    private function jsonResponse(object $json): ApiResponse&MockObject
    {
        $response = $this->createMock(ApiResponse::class);
        $response->method('json')->willReturn($json);
        return $response;
    }

    /**
     * @param list<array<string, int|string>> $attachments
     */
    private function smsRecord(array $attachments): ApiResponse&MockObject
    {
        return $this->textResponse(Json::encode(['type' => 'SMS', 'attachments' => $attachments]));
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
