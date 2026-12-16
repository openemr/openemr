<?php

/**
 * Sends a real-time claim status request: gets an OAuth client credentials
 * token from the partner's token endpoint, then posts the request as JSON to
 * its claim status endpoint (the Optum / Change Healthcare claim status API)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use OpenEMR\Common\Utils\Json;
use Psr\Http\Message\ResponseInterface;

final readonly class ClaimStatusClient
{
    public function __construct(private ClientInterface $httpClient)
    {
    }

    /**
     * @throws ClaimStatusException when no token is issued or the response is not JSON
     */
    public function check(ClaimStatusPartner $partner, ClaimStatusInquiry $inquiry): ClaimStatusResponse
    {
        $token = $this->token($partner);
        $response = $this->send('POST', $partner->claimStatusEndpoint, [
            RequestOptions::HEADERS => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
            RequestOptions::JSON => $inquiry->toRequestBody(),
        ]);

        return new ClaimStatusResponse($response->getStatusCode(), self::decode($response, 'claim status'));
    }

    /**
     * @throws ClaimStatusException
     */
    private function token(ClaimStatusPartner $partner): string
    {
        $response = $this->send('POST', $partner->tokenEndpoint, [
            RequestOptions::HEADERS => ['Accept' => 'application/json'],
            RequestOptions::FORM_PARAMS => [
                'grant_type' => 'client_credentials',
                'client_id' => $partner->clientId,
                'client_secret' => $partner->clientSecret,
            ],
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new ClaimStatusException(
                'The token endpoint returned HTTP ' . $response->getStatusCode() . '; check the Client ID and Client Secret'
            );
        }

        $token = self::decode($response, 'token')['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new ClaimStatusException('The token endpoint did not return an access token');
        }
        return $token;
    }

    /**
     * @param array<string, mixed> $options
     * @throws ClaimStatusException
     */
    private function send(string $method, string $url, array $options): ResponseInterface
    {
        try {
            // No redirects: one could send the secret or the patient to an http URL.
            // A redirect comes back as its 3xx status instead.
            return $this->httpClient->request($method, $url, $options + [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
            ]);
        } catch (GuzzleException $e) {
            throw new ClaimStatusException('Could not reach ' . $url, 0, $e);
        }
    }

    /**
     * @return array<mixed>
     * @throws ClaimStatusException
     */
    private static function decode(ResponseInterface $response, string $what): array
    {
        try {
            $body = Json::decode((string) $response->getBody());
        } catch (\JsonException $e) {
            throw new ClaimStatusException(
                'The ' . $what . ' endpoint returned HTTP ' . $response->getStatusCode() . ' without a JSON body',
                0,
                $e,
            );
        }
        if (!is_array($body)) {
            throw new ClaimStatusException('The ' . $what . ' endpoint returned unexpected JSON');
        }
        return $body;
    }
}
