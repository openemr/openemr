<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use Lcobucci\JWT\Signer\Key\InMemory;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Tests\Support\OAuth2\TestJwks;
use OpenEMR\Tools\OAuth2\ClientCredentialsAssertionGenerator;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

/**
 * BulkAPITestClient is a test client for the OpenEMR Bulk API.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 *
 */
class BulkAPITestClient extends ApiTestClient
{
    protected string $baseUrl;

    private string $scopes = self::SYSTEM_SCOPES;

    public function __construct(string $baseUrl, bool $isHttpErrorEnabled = true, int $timeOut = 10)
    {
        parent::__construct($baseUrl, $isHttpErrorEnabled, $timeOut);
        $this->baseUrl = $baseUrl;
    }

    const SYSTEM_SCOPES = 'system/Group.$export system/Binary.read system/*.$bulkdata-status system/Patient.read system/Medication.read system/AllergyIntolerance.read system/CarePlan.read system/CareTeam.read system/Condition.read system/Device.read system/DiagnosticReport.read system/DocumentReference.read system/Encounter.read system/Goal.read system/Immunization.read system/Location.read system/MedicationRequest.read system/Observation.read system/Organization.read system/Practitioner.read system/Procedure.read system/Provenance.read';
    const SYSTEM_SCOPES_V2 = 'system/Patient.$export system/Group.$export system/*.$bulkdata-status system/*.$export system/Patient.rs system/Group.rs system/Medication.rs system/AllergyIntolerance.rs system/CarePlan.rs system/CareTeam.rs system/Condition.rs system/Device.rs system/DiagnosticReport.rs system/DocumentReference.rs system/Encounter.rs system/Goal.rs system/Immunization.rs system/Location.rs system/MedicationRequest.rs system/Observation.rs system/Organization.rs system/Practitioner.rs system/Procedure.rs system/Provenance.rs system/Binary.rs system/ServiceRequest.rs system/Specimen.rs system/QuestionnaireResponse.rs';

    public function setScopesForBulkData(string $scopes): void
    {
        $this->scopes = $scopes;
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function setAuthToken(string $authURL, array $credentials = [], string $client = 'private'): ResponseInterface
    {
        if (($credentials['client_id'] ?? '') !== '') {
            // @codeCoverageIgnoreStart Defensive guard against malformed credentials input.
            if (!is_string($credentials['client_id'])) {
                throw new \InvalidArgumentException('credentials[client_id] must be a string');
            }
            // @codeCoverageIgnoreEnd
            $this->client_id = $credentials['client_id'];
        }
        if (!(($credentials['jwks'] ?? null) === null && ($credentials['private_key'] ?? null) === null && ($credentials['public_key'] ?? null) === null)) {
            $privateKey = $credentials['private_key'];
            $publicKey = $credentials['public_key'];
            $kid = $credentials['kid'] ?? null;
        } else {
            $kid = TestJwks::KID;
            $keyLocation = __DIR__ . "/../data/Unit/Common/Auth/Grant/";
            $jwksFile = $keyLocation . "jwk-public-valid.json";
            if (!file_exists($jwksFile)) {
                throw new \RuntimeException("JWKs file not found: " . $jwksFile);
            }
            $credentials['jwks'] = json_decode((string) file_get_contents($jwksFile));
            $privateKey = InMemory::file($keyLocation . "openemr-rsa384-private.key");
            $publicKey = InMemory::file($keyLocation . "openemr-rsa384-public.pem");
        }

        if ($this->client_id === null || $this->client_id === '') {
            $clientEntity = $this->registerClient($authURL, $credentials['jwks']);
            $identifier = $clientEntity->getIdentifier();
            if (!is_string($identifier) || $identifier === '') {
                // @codeCoverageIgnoreStart
                // Defensive: a working registration endpoint always returns a client_id.
                throw new \RuntimeException('Client registration returned no client_id');
                // @codeCoverageIgnoreEnd
            }
            $this->client_id = $identifier;
        }

        if (!is_string($kid) || $kid === '') {
            // @codeCoverageIgnoreStart Defensive guard against malformed credentials input.
            throw new \InvalidArgumentException('credentials[kid] must name the signing key in credentials[jwks]');
            // @codeCoverageIgnoreEnd
        }

        $oauthTokenUrl = $this->baseUrl . $authURL . '/token';
        /** @var InMemory $privateKey */
        $assertion = ClientCredentialsAssertionGenerator::generateAssertion(
            $privateKey,
            /** @var InMemory $publicKey */
            $publicKey,
            $oauthTokenUrl,
            $this->client_id,
            $kid,
        );
        $authBody = [
            "client_assertion_type" => CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE,
            "client_assertion" => $assertion,
            "grant_type" => "client_credentials",
            "client_id" => $this->client_id,
            "scope" => $this->scopes
        ];
        $this->headers = [
            "Accept" => "application/json",
            "Content-Type" => "application/x-www-form-urlencoded"
        ];
        $authResponse = $this->post($oauthTokenUrl, $authBody, false);
        // set headers back to default
        $this->headers = [
            "Accept" => "application/json",
            "Content-Type" => "application/json"
        ];
        if ($authResponse->getStatusCode() === 200) {
            /** @var \stdClass&object{access_token: string} $responseBody */
            $responseBody = json_decode((string) $authResponse->getBody());
            $this->headers[self::AUTHORIZATION_HEADER] = "Bearer " . $responseBody->access_token;
            // credentials grant only has access token
            $this->access_token = $responseBody->access_token;
        }

        return $authResponse;
    }

    /**
     * @param mixed $jwks
     */
    public function registerClient(string $authURL, $jwks): ClientEntity
    {
        // DCR with the active scope set so scopes a caller selected via
        // setScopesForBulkData are actually registered on the client,
        // not silently narrowed to SYSTEM_SCOPES at DCR time and then
        // intersected-out at /token issuance. The pre-existing shape
        // hardcoded SYSTEM_SCOPES here; any test that wanted V2 would
        // mint a V1-scoped bearer and 401 on any route that needed a
        // V2-only scope like Patient.$export.
        $clientBody = [
            "application_type" => 'private',
            "redirect_uris" => ["https://client.example.org/callback"],
            "client_name" => "Bulk API Private Test Client",
            "token_endpoint_auth_method" => "client_secret_post",
            "contacts" => ["me@example.org", "them@example.org"],
            "scope" => $this->scopes
            ,'jwks' => $jwks
        ];
        $clientResponse = $this->post($authURL . '/registration', $clientBody);
        if ($clientResponse->getStatusCode() >= 400) {
            throw new \RuntimeException("Client registration failed with status code: " . $clientResponse->getStatusCode());
        }
        $clientResponseBodyRaw = (string) $clientResponse->getBody();
        /** @var (\stdClass&object{client_id: string, client_secret: string})|null $clientResponseBody */
        $clientResponseBody = json_decode($clientResponseBodyRaw);
        if ($clientResponseBody === null) {
            throw new \RuntimeException("Client registration response could not be decoded");
        }
        $this->client_id = $clientResponseBody->client_id;
        $this->client_secret = $clientResponseBody->client_secret;
        // we need to enable the app otherwise we can't use it.
        $clientRepository = new ClientRepository();
        $clientRepository->setSystemLogger(new NullLogger());
        $clientEntity = $clientRepository->getClientEntity($this->client_id);
        // @codeCoverageIgnoreStart Defensive guard against ClientRepository contract drift.
        if (!$clientEntity instanceof ClientEntity) {
            throw new \RuntimeException('Expected ' . ClientEntity::class . ' from ClientRepository::getClientEntity');
        }
        // @codeCoverageIgnoreEnd
        $clientRepository->saveIsEnabled($clientEntity, true);
        return $clientEntity;
    }

    /**
     * Send a DELETE with query parameters (not a path-id DELETE).
     *
     * `ApiTestClient::delete()` is spec'd for `/resource/{id}`-shaped
     * deletes and appends `$id` as a path segment. The Bulk Data IG
     * `DELETE /$bulkdata-status?job=<uuid>` uses a query parameter, not
     * a path segment, so this helper issues the DELETE directly against
     * the Guzzle client with the query string appended to the URL.
     *
     * @param array<string, string> $query
     */
    public function deleteWithQuery(string $url, array $query): ResponseInterface
    {
        $qs = http_build_query($query);
        $resourceUrl = $url . ($qs !== '' ? '?' . $qs : '');
        return $this->client->delete($resourceUrl, ["headers" => $this->headers]);
    }
}
