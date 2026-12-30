<?php

/**
 * Internal HTTP transport. Owns credentials, base URL, auth, and JSON decoding.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Internal HTTP transport. Owns credentials, base URL, auth, and JSON decoding.
 *
 * @internal
 */
final readonly class Transport
{
    private string $spaceUrl;
    private ClientInterface $http;

    public function __construct(
        private string $projectId,
        private string $apiToken,
        string $spaceUrl,
        ?ClientInterface $http = null
    ) {
        $this->spaceUrl = self::normalizeSpace($spaceUrl);
        $this->http = $http ?? new GuzzleClient();
    }

    private static function normalizeSpace(string $space): string
    {
        $space = preg_replace('#^https?://#i', '', trim($space)) ?? $space;
        return rtrim($space, '/');
    }

    private function faxesBase(): string
    {
        return 'https://' . $this->spaceUrl
            . '/api/laml/2010-04-01/Accounts/' . rawurlencode($this->projectId) . '/Faxes';
    }

    /**
     * Issue a request against the Faxes resource and decode the JSON body.
     *
     * @param array<string, mixed> $opts
     * @return array<mixed, mixed>
     * @throws RestException
     */
    public function request(string $method, string $path = '', array $opts = []): array
    {
        return $this->send($method, $this->faxesBase() . $path, $opts, true) ?? [];
    }

    /**
     * Issue a request that returns no body (e.g. DELETE -> 204). True on 2xx.
     *
     * @throws RestException
     */
    public function requestNoContent(string $method, string $path = ''): bool
    {
        $this->send($method, $this->faxesBase() . $path, [], false);
        return true;
    }

    /**
     * @return array<mixed, mixed>
     * @throws RestException
     */
    public function requestAbsolute(string $method, string $uri): array
    {
        $url = str_starts_with($uri, 'http')
            ? $uri
            : 'https://' . $this->spaceUrl . '/' . ltrim($uri, '/');
        return $this->send($method, $url, [], true) ?? [];
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<mixed, mixed>|null Decoded body when $expectJson, else null.
     * @throws RestException
     */
    private function send(string $method, string $url, array $opts, bool $expectJson): ?array
    {
        $options = array_merge(
            [
                'auth' => [$this->projectId, $this->apiToken],
                'headers' => ['Accept' => 'application/json'],
                'http_errors' => true,
            ],
            $opts
        );

        try {
            $response = $this->http->request($method, $url, $options);
        } catch (GuzzleException $e) {
            throw new RestException('SignalWire request failed: ' . $e->getMessage(), (int)$e->getCode(), $e);
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        if ($status < 200 || $status >= 300) {
            throw new RestException('SignalWire returned HTTP ' . $status . ': ' . self::snippet($body), $status);
        }

        if (!$expectJson) {
            return null;
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RestException(
                'SignalWire returned a non-JSON body (HTTP ' . $status . '): ' . self::snippet($body),
                $status
            );
        }

        return $decoded;
    }

    private static function snippet(string $body): string
    {
        $body = trim($body);
        return strlen($body) > 300 ? substr($body, 0, 300) . '…' : $body;
    }
}
