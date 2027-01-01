<?php

/**
 * CustomRefreshTokenGrant Handles the custom nature of some of our scope api requests to differentiate between the
 * standard api and the regular api.  Since we don't have access to the old refresh token scopes when we are creating
 * our scope repository, we initialize them here so we can use them in our scope repo.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2020 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Grant;

use DateInterval;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\OEIdTokenResponse;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientTokenVersionGuard;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\JWTClientAuthenticationService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class CustomRefreshTokenGrant extends RefreshTokenGrant
{
    use LoggerAwareTrait;
    use ClientGrantTypeGuardTrait;
    use ClientTokenVersionTrait;

    /**
     * Error code league/oauth2-server gives OAuthServerException::invalidRefreshToken().
     */
    private const INVALID_REFRESH_TOKEN_ERROR_CODE = 8;

    private JWTClientAuthenticationService $jwtAuthService;

    /**
     * Per-request memo for validateClient() results. Both our
     * override respondToAccessTokenRequest() and the parent's
     * implementation call $this->validateClient($request) on the
     * same request object — for JWT-authenticated clients the second
     * call would fail because validateJWTClientAssertion records a
     * one-time JTI on the first call. Cache by spl_object_id so the
     * second call reuses the result.
     *
     * Keyed by spl_object_id($request); value is the ClientEntity
     * returned by the previous validation.
     *
     * @var array<int, ClientEntity>
     */
    private array $validateClientMemo = [];

    public function __construct(RefreshTokenRepositoryInterface $refreshTokenRepository)
    {
        parent::__construct($refreshTokenRepository);
    }


    public function setJWTAuthenticationService(JWTClientAuthenticationService $jwtAuthService): void
    {
        $this->jwtAuthService = $jwtAuthService;
    }

    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL
    ) {
        $client = $this->validateClient($request);
        $oldRefreshToken = $this->validateOldRefreshToken($request, $client->getIdentifier());
        $userId = is_string($oldRefreshToken['user_id'] ?? null) ? $oldRefreshToken['user_id'] : null;
        $identityType = 'staff';
        if ($userId !== null) {
            // No userrole in refresh grant: determine identity type by checking
            // whether the UUID exists in patient_data (patient) or not (staff).
            // A deleted staff user won't be in patient_data either, so they fall
            // through to 'staff' and capture() will throw LogicException.
            $patientRow = QueryUtils::querySingleRow(
                'SELECT id FROM patient_data WHERE uuid = ?',
                [UuidRegistry::uuidToBytes($userId)],
                false
            );
            if (is_array($patientRow)) {
                $identityType = 'patient';
            }
            UserTokenVersionGuard::capture($userId, $identityType);
        }
        $this->logger()->debug("CustomRefreshTokenGrant->respondToAccessTokenRequest() scope info", [
            "oldRefreshToken['scopes']" => $oldRefreshToken['scopes'],
            "requestParameter['scopes']" => $this->getRequestParameter('scope', $request, null),
            "_REQUEST['scope']" => $_REQUEST['scope'] ?? ""
            ]);

        // we are going to grab our old access token and grab any context information that we may have
        if ($this->accessTokenRepository instanceof AccessTokenRepository) {
            $oldToken = $this->accessTokenRepository->getTokenByToken($oldRefreshToken['access_token_id']);
            $context = $oldToken['context'] ?? '{}';
            if (!empty($context)) {
                try {
                    $decodedContext = Json::decode((string) $context);
                    if (is_array($decodedContext)) {
                        $this->accessTokenRepository->setContextForNewTokens($decodedContext);
                        if ($responseType instanceof OEIdTokenResponse) {
                            $responseType->setContextForNewTokens($decodedContext);
                        }
                    }
                } catch (\JsonException $exception) {
                    $this->logger()->error("OpenEMR Error: failed to decode token context json", ['exception' => $exception, 'tokenId' => $oldRefreshToken['access_token_id']]);
                }
            }
        }
        // League checks the old refresh token, revokes it and saves its replacements in separate
        // steps. Lock it for all of them, so no revocation lands in between. Client guard is
        // outermost, user guard inside it, lock + save innermost. Lock order: client → user →
        // refresh token, matching AuthUtils (users → api_refresh_token → api_token).
        return ClientTokenVersionGuard::runUnlessRevoked(
            $client,
            function () use ($request, $responseType, $accessTokenTTL, $oldRefreshToken, $userId): ResponseTypeInterface {
                $result = UserTokenVersionGuard::runUnlessRevoked(
                    $userId,
                    function () use ($request, $responseType, $accessTokenTTL, $oldRefreshToken): ResponseTypeInterface {
                        $this->lockOldRefreshToken($oldRefreshToken['refresh_token_id'] ?? null);
                        return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
                    }
                );
                /** @var ResponseTypeInterface $result */
                return $result;
            }
        );
    }

    /**
     * @throws OAuthServerException when the token was revoked after League's first check of it
     */
    private function lockOldRefreshToken(mixed $tokenId): void
    {
        if (!($this->refreshTokenRepository instanceof RefreshTokenRepository)) {
            throw new \LogicException('The refresh token grant needs a repository that can lock tokens');
        }
        if (!is_string($tokenId) || !$this->refreshTokenRepository->lockUnrevoked($tokenId)) {
            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
    }

    /**
     * Report an unusable refresh token as a 400 invalid_grant error (RFC 6749 section 5.2).
     *
     * league/oauth2-server 8.x reports an expired, revoked, undecryptable or other client's
     * refresh token as a 401 invalid_request error (OAuthServerException::invalidRefreshToken(),
     * error code 8); 9.0.0 changed that factory to 400 invalid_grant. Spec-compliant clients
     * watch for invalid_grant to know the refresh token is dead and the user must sign in again.
     *
     * @param ServerRequestInterface $request
     * @param string                 $clientId
     *
     * @throws OAuthServerException
     *
     * @return array<mixed>
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, $clientId)
    {
        try {
            return parent::validateOldRefreshToken($request, $clientId);
        } catch (OAuthServerException $exception) {
            if ($exception->getCode() !== self::INVALID_REFRESH_TOKEN_ERROR_CODE) {
                throw $exception;
            }
            throw new OAuthServerException(
                $exception->getMessage(),
                self::INVALID_REFRESH_TOKEN_ERROR_CODE,
                'invalid_grant',
                400,
                $exception->getHint(),
                null,
                $exception
            );
        }
    }

    /**
     * Validate scopes in the request and initialize our scope repository with the scopes from the request.
     *
     * @param string|array $scopes
     * @param string       $redirectUri
     *
     * @throws OAuthServerException
     *
     * @return ScopeEntityInterface[]
     */
    public function validateScopes($scopes, $redirectUri = null)
    {
        // TODO: @adunsulag I'm not sure this function is needed anymore since we now validate against the
        // entire server supported scopes.
        $this->logger()->debug("CustomRefreshTokenGrant->validateScopes() Attempting to validateScopes", ["scopes" => $scopes]);
        $scopeRepo = $this->scopeRepository;
        if (\is_array($scopes)) {
            $scopes = $this->convertScopesArrayToQueryString($scopes);
        }

        // the scopes will either come from the request,
        // or will come from the OLD refresh token which is
        // exactly what we want to build our requests off

        // TODO: the RefreshTokenGrant requires the sub-scopes to be the EXACT same identifier as the old refresh token
        // this means that a request for a new access token with something like patient/Patient.r when the refresh token
        // has patient/Patient.rs will fail.  This is because the scopes are validated against the old refresh token scopes.
        // if people want this behavior we need to rewrite this method or they can grab a new refresh token with the correct scopes.
        $validScopes = parent::validateScopes($scopes, $redirectUri);
        $this->logger()->debug("CustomRefreshTokenGrant->validateScopes() scopes validated", ["scopes" => json_encode($validScopes)]);
        return $validScopes;
    }

    /**
     * Converts a scopes query array to a string so its in the format we need for the scope repository
     */
    private function convertScopesArrayToQueryString(array $scopes): string
    {
        return implode(' ', $scopes);
    }

    /**
     * Override to support JWT client assertions, otherwise fall back to traditional client secret authentication.
     *
     * @return array
     * @throws OAuthServerException
     */
    protected function getClientCredentials(ServerRequestInterface $request)
    {
        $logger = $this->logger();
        // Check if JWT authentication service is available and request has JWT assertion
        if (isset($this->jwtAuthService) && $this->jwtAuthService->hasJWTClientAssertion($request)) {
            $logger->debug('CustomRefreshTokenGrant::getClientCredentials: Detected JWT client assertion, using asymmetric authentication');

            try {
                // Extract client ID from JWT
                $clientId = $this->jwtAuthService->extractClientIdFromJWT($request);
                $logger->debug("CustomRefreshTokenGrant::getClientCredentials: Extracted client ID from JWT", ['client_id' => $clientId]);
            } catch (OAuthServerException $e) {
                $logger->error(
                    'CustomRefreshTokenGrant::getClientCredentials: Failed to extract client ID from JWT',
                    ['error' => $e->getMessage(), 'hint' => $e->getHint()]
                );
                throw $e;
            }
            return [$clientId, null]; // No client secret for JWT authentication
        }

        // Fall back to traditional client secret authentication
        $logger->debug('CustomRefreshTokenGrant::getClientCredentials: Using traditional client secret authentication');
        return parent::getClientCredentials($request);
    }

    /**
     * Authenticates the refresh-token client either via a JWT client
     * assertion or a shared client secret. When a JWT assertion is
     * present it is validated directly and the parent shared-secret
     * check is skipped; otherwise the parent runs and enforces
     * whatever ClientRepository::validateClient() requires (which for
     * a confidential client is a matching client_secret).
     *
     * Result is memoized per request object so the same client is
     * returned on repeat calls within a single refresh flow — the
     * parent respondToAccessTokenRequest() runs validateClient()
     * again after our override does, and validateJWTClientAssertion
     * records a one-time JTI that would fail the second call.
     */
    protected function validateClient(ServerRequestInterface $request)
    {
        $requestKey = spl_object_id($request);
        if (isset($this->validateClientMemo[$requestKey])) {
            return $this->validateClientMemo[$requestKey];
        }
        if (isset($this->jwtAuthService) && $this->jwtAuthService->hasJWTClientAssertion($request)) {
            $clientId = $this->jwtAuthService->extractClientIdFromJWT($request);
            $client = $this->clientRepository->getClientEntity($clientId);
            if (!($client instanceof ClientEntity)) {
                throw OAuthServerException::invalidClient($request);
            }
            $this->jwtAuthService->validateJWTClientAssertion($request, $client);
        } else {
            $tokenVersion = $this->readTokenVersion($request);
            $client = parent::validateClient($request);
            if (!($client instanceof ClientEntity)) {
                // $client may be false / null / a non-ClientEntity, so
                // don't dereference it here. Log the client_id from the
                // request if we can get it.
                $this->logger()->error(
                    "Client returned was not a valid ClientEntity",
                    ['client' => $this->getRequestParameter('client_id', $request, null)]
                );
                throw OAuthServerException::invalidClient($request);
            }
            $client->setTokenVersion($tokenVersion);
        }
        if (!$client->isEnabled()) {
            $this->logger()->error("Client {client} returned was not enabled", ['client' => $client->getIdentifier()]);
            throw OAuthServerException::invalidClient($request);
        }
        $this->assertClientMayUseGrant($client, $this->getIdentifier(), $this->logger);
        $this->validateClientMemo[$requestKey] = $client;
        return $client;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
