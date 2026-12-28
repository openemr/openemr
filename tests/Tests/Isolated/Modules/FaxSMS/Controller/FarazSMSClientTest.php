<?php

/**
 * Isolated unit tests for the Faraz SMS provider.
 *
 * Network-free: the client constructor is disabled, credentials and ACL are
 * stubbed, and postJson() is mocked so each test can assert the Faraz SMS
 * request URL, case-sensitive Api-Key header, and JSON payload.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\Controller {
    if (!function_exists('OpenEMR\Modules\FaxSMS\Controller\xlt')) {
        function xlt(string $s): string
        {
            return $s;
        }
    }
}

namespace {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'OpenEMR\\Modules\\FaxSMS\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        $file = __DIR__
            . '/../../../../../../interface/modules/custom_modules/oe-module-faxsms/src/'
            . $relative;
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\Controller {

    use OpenEMR\Modules\FaxSMS\Controller\FarazSMSClient;
    use OpenEMR\Modules\FaxSMS\Enums\ServiceType;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\MockObject\MockObject;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;
    use Symfony\Component\HttpFoundation\Request;

    final class FarazSMSClientTest extends TestCase
    {
        private const API_KEY = 'saved-faraz-key';
        private const LINE_NUMBER = '90008361';
        private const RECIPIENT = '09121234567';

        /**
         * @return iterable<string, array{array<string, string>}>
         *
         * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
         */
        public static function missingCredentialProvider(): iterable
        {
            yield 'none loaded' => [[]];
            yield 'empty defaults' => [['api_key' => '', 'line_number' => '']];
            yield 'missing api key' => [['api_key' => '', 'line_number' => self::LINE_NUMBER]];
            yield 'missing line number' => [['api_key' => self::API_KEY, 'line_number' => '']];
        }

        /**
         * @param array<string, string> $credentials
         */
        #[DataProvider('missingCredentialProvider')]
        public function testMissingCredentialsSendNothing(array $credentials): void
        {
            $client = $this->client($credentials);
            $client->expects($this->never())->method('postJson');

            self::assertSame(
                'Error: Faraz SMS credentials are not set up.',
                $client->sendSMS(self::RECIPIENT, '', 'Your appointment is tomorrow.', '')
            );
        }

        public function testMissingRecipientIsRejected(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->never())->method('postJson');

            self::assertSame(
                'Error: no recipient phone number.',
                $client->sendSMS('', '', 'Your appointment is tomorrow.', '')
            );
        }

        public function testUnusableRecipientIsRejected(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->never())->method('postJson');

            self::assertSame(
                'Error: no recipient phone number.',
                $client->sendSMS('( )', '', 'Your appointment is tomorrow.', '')
            );
        }

        public function testSuccessfulSimpleSmsSend(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())
                ->method('postJson')
                ->with(
                    'https://api.farazsms.com/ws/v1/sms/simple',
                    [
                        'Api-Key' => self::API_KEY,
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                    ],
                    [
                        'text' => 'Your appointment is tomorrow.',
                        'recipients' => [self::RECIPIENT],
                        'line_number' => self::LINE_NUMBER,
                        'number_format' => 'english',
                    ]
                )
                ->willReturn([
                    'statusCode' => 200,
                    'body' => '{"status":"success","message":"","data":{"id":6976329}}',
                ]);

            self::assertSame(
                'Message Sent',
                $client->sendSMS(self::RECIPIENT, '', 'Your appointment is tomorrow.', '')
            );
        }

        public function testSuccessfulSendNormalizesInternationalRecipient(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())
                ->method('postJson')
                ->with(
                    'https://api.farazsms.com/ws/v1/sms/simple',
                    $this->anything(),
                    $this->callback(static function (array $payload): bool {
                        return ($payload['recipients'] ?? null) === ['09121234567'];
                    })
                )
                ->willReturn(['statusCode' => 201, 'body' => '{"status":"success"}']);

            self::assertSame(
                'Message Sent',
                $client->sendSMS('+989121234567', '', 'Hello', '')
            );
        }

        public function testHttpTwoXxWithoutStatusIsTreatedAsSuccess(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())->method('postJson')->willReturn([
                'statusCode' => 200,
                'body' => '{"data":{"id":1}}',
            ]);

            self::assertSame(
                'Message Sent',
                $client->sendSMS(self::RECIPIENT, '', 'Hello', '')
            );
        }

        public function testCustomBaseUrlIsUsedWhenConfigured(): void
        {
            $credentials = $this->savedCredentials();
            $credentials['api_base_url'] = 'https://sms.example.test/';
            $client = $this->client($credentials);
            $client->expects($this->once())
                ->method('postJson')
                ->with(
                    'https://sms.example.test/ws/v1/sms/simple',
                    $this->anything(),
                    $this->anything()
                )
                ->willReturn(['statusCode' => 200, 'body' => '{"status":"success"}']);

            self::assertSame(
                'Message Sent',
                $client->sendSMS(self::RECIPIENT, '', 'Hello', '')
            );
        }

        public function testApiErrorStatusIsReported(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())->method('postJson')->willReturn([
                'statusCode' => 200,
                'body' => '{"status":"error","message":"Invalid API key"}',
            ]);

            self::assertSame(
                'Error: Invalid API key',
                $client->sendSMS(self::RECIPIENT, '', 'Hello', '')
            );
        }

        public function testHttpFailureIsReported(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())->method('postJson')->willReturn([
                'statusCode' => 401,
                'body' => '{"status":"error","message":"Unauthorized"}',
            ]);

            self::assertSame(
                'Error: Faraz SMS request failed. Unauthorized',
                $client->sendSMS(self::RECIPIENT, '', 'Hello', '')
            );
        }

        public function testTransportFailureIsReported(): void
        {
            $client = $this->client($this->savedCredentials());
            $client->expects($this->once())->method('postJson')->willReturn([
                'statusCode' => 0,
                'body' => '',
            ]);

            self::assertSame(
                'Error: Faraz SMS request failed.',
                $client->sendSMS(self::RECIPIENT, '', 'Hello', '')
            );
        }

        public function testServiceFactoryResolvesFarazSmsClient(): void
        {
            self::assertSame('_farazsms', ServiceType::FARAZ_SMS->getVendorKey());
            self::assertContains(ServiceType::FARAZ_SMS, ServiceType::casesForChannel('sms'));

            $factorySource = file_get_contents(
                dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-faxsms/src/Service/ServiceFactory.php'
            );
            self::assertIsString($factorySource);
            self::assertStringContainsString('ServiceType::FARAZ_SMS->value', $factorySource);
            self::assertStringContainsString('new FarazSMSClient($request)', $factorySource);

            $dispatchSource = file_get_contents(
                dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-faxsms/src/Controller/AppDispatch.php'
            );
            self::assertIsString($dispatchSource);
            self::assertStringContainsString('ServiceFactory::create(', $dispatchSource);
        }

        /**
         * @return array<string, string>
         */
        private function savedCredentials(): array
        {
            return [
                'api_key' => self::API_KEY,
                'line_number' => self::LINE_NUMBER,
            ];
        }

        /**
         * @param array<string, string> $credentials
         */
        private function client(array $credentials): FarazSMSClient&MockObject
        {
            $client = $this->getMockBuilder(FarazSMSClient::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['authenticate', 'getCredentials', 'postJson'])
                ->getMock();
            $client->method('authenticate')->willReturn(1);
            $client->method('getCredentials')->willReturn($credentials);
            (new ReflectionProperty(FarazSMSClient::class, 'request'))->setValue(
                $client,
                Request::create('/', 'POST')
            );

            return $client;
        }
    }
}
