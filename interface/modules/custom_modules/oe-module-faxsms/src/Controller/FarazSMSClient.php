<?php

/**
 * Faraz SMS Controller
 *
 * Sends SMS through the official Faraz SMS Web Service
 * (https://docs.farazsms.com, https://api.farazsms.com).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\Controller;

use Composer\Pcre\Preg;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Contracts\SmsChannelInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

class FarazSMSClient extends AppDispatch implements SmsChannelInterface
{
    public const DEFAULT_BASE_URL = 'https://api.farazsms.com';

    private const SIMPLE_SMS_PATH = '/ws/v1/sms/simple';
    private const PATTERN_SMS_PATH = '/ws/v1/sms/pattern';

    private readonly ClientInterface $http;

    public function __construct(Request $request, ?ClientInterface $http = null)
    {
        $smsEnabled = OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null;
        if ($smsEnabled === null || $smsEnabled === false || $smsEnabled === 0 || $smsEnabled === '0' || $smsEnabled === '') {
            throw new RuntimeException(xlt('Access denied! Module not enabled'));
        }
        $this->http = $http ?? new GuzzleClient();
        parent::__construct($request);
    }

    public function sendSMS(?string $toPhone = '', string $subject = '', string $message = '', string $from = ''): string
    {
        $authErrorMsg = $this->authenticate();
        if ($authErrorMsg !== 1) {
            return (string) $authErrorMsg;
        }

        // The SMS route calls this with no arguments and sends the posted fields.
        // Internal callers pass their own values, so a blank one never picks up request input.
        if (func_num_args() === 0) {
            $toPhone = $this->request->request->getString('phone');
            $message = $this->request->request->getString('comments');
        }
        if ($toPhone === null || $toPhone === '') {
            return xlt('Error: no recipient phone number.');
        }

        $recipient = $this->normalizeRecipient($toPhone);
        if ($recipient === '') {
            return xlt('Error: no recipient phone number.');
        }

        $credentials = $this->resolvedCredentials();
        $apiKey = $this->credentialString($credentials, 'api_key', 'appKey');
        $lineNumber = $from !== '' ? trim($from) : $this->credentialString($credentials, 'line_number', 'phone', 'smsNumber');
        if ($apiKey === '' || $lineNumber === '') {
            return xlt('Error: Faraz SMS credentials are not set up.');
        }

        $payload = [
            'text' => $message,
            'recipients' => [$recipient],
            'line_number' => $lineNumber,
            'number_format' => 'english',
        ];

        return $this->dispatchSms(self::SIMPLE_SMS_PATH, $apiKey, $credentials, $payload);
    }

    /**
     * Send a Faraz SMS pattern (template) message.
     *
     * @param array<string, string> $attributes Pattern placeholder values.
     */
    public function sendPatternSMS(
        string $code,
        string $recipient,
        array $attributes = [],
        string $lineNumber = '',
    ): string {
        $authErrorMsg = $this->authenticate();
        if ($authErrorMsg !== 1) {
            return (string) $authErrorMsg;
        }
        if ($code === '') {
            return xlt('Error: Faraz SMS pattern code is required.');
        }

        $normalized = $this->normalizeRecipient($recipient);
        if ($normalized === '') {
            return xlt('Error: no recipient phone number.');
        }

        $credentials = $this->resolvedCredentials();
        $apiKey = $this->credentialString($credentials, 'api_key', 'appKey');
        $from = $lineNumber !== '' ? trim($lineNumber) : $this->credentialString($credentials, 'line_number', 'phone', 'smsNumber');
        if ($apiKey === '' || $from === '') {
            return xlt('Error: Faraz SMS credentials are not set up.');
        }

        $payload = [
            'code' => $code,
            'recipient' => $normalized,
            'attributes' => $attributes,
            'line_number' => $from,
            'number_format' => 'english',
        ];

        return $this->dispatchSms(self::PATTERN_SMS_PATH, $apiKey, $credentials, $payload);
    }

    /**
     * POST a JSON body to the Faraz SMS API and return the HTTP status plus body.
     *
     * Tests override this seam so send paths never reach the network.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $payload
     *
     * @return array{statusCode: int, body: string}
     */
    protected function postJson(string $url, array $headers, array $payload): array
    {
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => $headers,
                'json' => $payload,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            ServiceContainer::getLogger()->error('Faraz SMS request failed', [
                'exception' => $e,
            ]);
            return ['statusCode' => 0, 'body' => ''];
        }

        return [
            'statusCode' => $response->getStatusCode(),
            'body' => (string) $response->getBody(),
        ];
    }

    public function fetchReminderCount(): string|bool
    {
        return '0';
    }

    public function fetchSMSList(bool $uiDateRangeFlag = true): false|string|null
    {
        return '[]';
    }

    public function getCallLogs(): string
    {
        return xlt('Not Supported');
    }

    /**
     * @param array{0: string, 1: string} $acl
     */
    public function authenticate(array $acl = ['patients', 'appt']): int
    {
        [$section, $value] = $acl;
        return $this->verifyAcl($section, $value) ? 1 : 0;
    }

    /**
     * @param array<mixed> $credentials
     * @param array<string, mixed> $payload
     */
    private function dispatchSms(string $path, string $apiKey, array $credentials, array $payload): string
    {
        $baseUrl = $this->resolveBaseUrl($credentials);
        if ($baseUrl === '') {
            return xlt('Error: Faraz SMS base URL is invalid.');
        }

        $result = $this->postJson(
            $baseUrl . $path,
            [
                'Api-Key' => $apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            $payload,
        );

        return $this->interpretResponse($result['statusCode'], $result['body']);
    }

    /**
     * @return array<mixed>
     */
    private function resolvedCredentials(): array
    {
        $credentials = $this->getCredentials();
        return is_array($credentials) ? $credentials : [];
    }

    /**
     * @param array<mixed> $credentials
     */
    private function credentialString(array $credentials, string ...$keys): string
    {
        foreach ($keys as $key) {
            $value = $credentials[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * @param array<mixed> $credentials
     */
    private function resolveBaseUrl(array $credentials): string
    {
        $configured = $this->credentialString($credentials, 'api_base_url');
        $baseUrl = $configured !== '' ? $configured : self::DEFAULT_BASE_URL;
        $baseUrl = rtrim($baseUrl, '/');
        if (!str_starts_with($baseUrl, 'https://')) {
            return '';
        }

        return $baseUrl;
    }

    /**
     * Normalize a recipient to the Faraz SMS 09XXXXXXXXX form when possible.
     */
    private function normalizeRecipient(string $phone): string
    {
        $digits = Preg::replace('/\D+/', '', $phone);
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0098') && strlen($digits) === 14) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0' . $digits;
        }

        return $digits;
    }

    private function interpretResponse(int $statusCode, string $body): string
    {
        if ($statusCode < 200 || $statusCode >= 300) {
            $detail = $this->errorDetailFromBody($body);
            if ($detail !== '') {
                return xlt('Error: Faraz SMS request failed.') . ' ' . $detail;
            }
            return xlt('Error: Faraz SMS request failed.');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return xlt('Message Sent');
        }

        $status = $decoded['status'] ?? null;
        if ($status === null || $status === '') {
            return xlt('Message Sent');
        }
        if (is_string($status) && strtolower($status) === 'success') {
            return xlt('Message Sent');
        }

        $detail = $this->payloadMessage($decoded);
        if ($detail !== '') {
            return xlt('Error:') . ' ' . $detail;
        }

        return xlt('Error: Faraz SMS request failed.');
    }

    private function errorDetailFromBody(string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return '';
        }

        return $this->payloadMessage($decoded);
    }

    /**
     * @param array<mixed> $decoded
     */
    private function payloadMessage(array $decoded): string
    {
        $message = $decoded['message'] ?? $decoded['messages'] ?? '';
        if (is_string($message)) {
            return trim($message);
        }
        if (!is_array($message)) {
            return '';
        }

        $parts = [];
        array_walk_recursive($message, static function (mixed $value) use (&$parts): void {
            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        });

        return implode(' ', $parts);
    }
}
