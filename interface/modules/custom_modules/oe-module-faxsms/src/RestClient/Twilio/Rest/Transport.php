<?php

/**
 * Internal HTTP transport. Owns credentials (HTTP Basic), the Messages base URL,
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\Twilio\Rest;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Internal HTTP transport. Owns credentials (HTTP Basic), the Messages base URL,
 * and JSON decoding.
 *
 * @internal
 */
final readonly class Transport
{
    private string $accountSid;
    private ClientInterface $http;

    public function __construct(
        private string $username,
        private string $password,
        ?string $accountSid = null,
        ?ClientInterface $http = null
    ) {
        // Twilio defaults the account SID to the auth username when not given.
        $this->accountSid = ($accountSid !== null && $accountSid !== '') ? $accountSid : $this->username;
        $this->http = $http ?? new GuzzleClient();
    }

    private function messagesBase(): string
    {
        return 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($this->accountSid) . '/Messages.json';
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<mixed, mixed>
     * @throws RestException
     */
    public function request(string $method, array $opts = []): array
    {
        return $this->send($method, $this->messagesBase(), $opts);
    }

    /**
     * Follow a Twilio next_page_uri (relative to api.twilio.com).
     *
     * @return array<mixed, mixed>
     * @throws RestException
     */
    public function requestAbsolute(string $method, string $uri): array
    {
        $url = str_starts_with($uri, 'http')
            ? $uri
            : 'https://api.twilio.com/' . ltrim($uri, '/');
        return $this->send($method, $url, []);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<mixed, mixed>
     * @throws RestException
     */
    private function send(string $method, string $url, array $opts): array
    {
        $options = array_merge(
            [
                'auth' => [$this->username, $this->password],
                'headers' => ['Accept' => 'application/json'],
                'http_errors' => true,
            ],
            $opts
        );

        try {
            $response = $this->http->request($method, $url, $options);
        } catch (GuzzleException $e) {
            throw new RestException('Twilio request failed: ' . $e->getMessage(), (int)$e->getCode(), $e);
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        if ($status < 200 || $status >= 300) {
            throw new RestException('Twilio returned HTTP ' . $status . ': ' . self::snippet($body), $status);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RestException('Twilio returned a non-JSON body (HTTP ' . $status . '): ' . self::snippet($body), $status);
        }

        return $decoded;
    }

    private static function snippet(string $body): string
    {
        $body = trim($body);
        return strlen($body) > 300 ? substr($body, 0, 300) . '…' : $body;
    }
}
