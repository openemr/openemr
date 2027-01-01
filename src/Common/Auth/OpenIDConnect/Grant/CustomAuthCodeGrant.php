<?php

/**
 * CustomAuthCodeGrant.php
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Grant;

use DateInterval;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\FHIR\SMART\SMARTLaunchToken;
use OpenEMR\Services\JWTClientAuthenticationService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class CustomAuthCodeGrant extends AuthCodeGrant
{
    use LoggerAwareTrait;
    use ClientGrantTypeGuardTrait;

    private array $openEMRCodeChallengeVerifiers;

    private JWTClientAuthenticationService $jwtAuthService;

    /**
     * @param string[] $expectedAudience The expected 'aud' query parameter to validate a JWT grant against
     */
    public function __construct(
        AuthCodeRepositoryInterface $authCodeRepository,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
        DateInterval $authCodeTTL,
        private array $expectedAudience
    ) {
        parent::__construct($authCodeRepository, $refreshTokenRepository, $authCodeTTL);
        // the only code challenge methods we allow
        $this->openEMRCodeChallengeVerifiers = ['S256' => true];
    }


    public function setJWTAuthenticationService(JWTClientAuthenticationService $jwtAuthService): void
    {
        $this->jwtAuthService = $jwtAuthService;
    }

    /**
     * @throws OAuthServerException
     */
    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequest
    {
        $logger = $this->logger();
        $logger->debug("CustomAuthCodeGrant::validateAuthorizationRequest start");

        // This function will force audience check if using launch scenario (ie. SMART).
        //  In non-launch scenario, it will only check audience if it has been provided in the request.
        $audience = $this->getQueryStringParameter(
            'aud',
            $request
        );
        $launch = $this->getQueryStringParameter(
            'launch',
            $request
        );

        // let's validate the aud param (if it exists)
        //  (note that this check is forced below if using launch scenario; so it is skipped here in the launch scenario)
        if (!empty($audience) && empty($launch)) {
            if (!in_array($audience, $this->expectedAudience)) {
                $this->logger()->error("CustomAuthCodeGrant::validateAuthorizationRequest: Aud parameter {audience} did not match authorized server in non-launch scenario", ['audience' => $audience, 'expected' => $this->expectedAudience]);
                throw OAuthServerException::invalidRequest("aud", "Aud parameter did not match authorized server");
            }
        } elseif (empty($audience) && empty($launch)) {
            $this->logger()->debug("CustomAuthCodeGrant::validateAuthorizationRequest: Aud parameter not provided (and non-launch scenario), so not validating aud (audience)");
        }

        // let's validate the launch param
        if (!empty($launch)) {
            if (!in_array($audience, $this->expectedAudience)) {
                $this->logger()->error("CustomAuthCodeGrant::validateAuthorizationRequest: Aud parameter {audience} did not match authorized server in launch scenario", ['audience' => $audience, 'expected' => $this->expectedAudience]);
                throw OAuthServerException::invalidRequest("aud", "Aud parameter did not match authorized server");
            }
            try {
                // check to see if we can deserialize the launch token
                SMARTLaunchToken::deserializeToken($launch);
            } catch (\JsonException | \InvalidArgumentException $exception) {
                // Avoid logging the raw launch token (opaque bearer-like value). Log only metadata.
                $this->logger()->error(
                    "CustomAuthCodeGrant::validateAuthorizationRequest:Failed to deserialize launch token",
                    [
                        'exception' => $exception,
                        'launch_len' => strlen($launch),
                        'launch_sha256' => hash('sha256', $launch),
                    ]
                );
                throw OAuthServerException::invalidRequest('launch', "launch parameter was incorrectly formatted or did not originate from this server");
            }
        }
        $this->validateCodeChallengeMethod($request);
        $authorizationRequest = parent::validateAuthorizationRequest($request);
        // the client asking for a code must be registered for the authorization_code grant
        $client = $authorizationRequest->getClient();
        if (!($client instanceof ClientEntity)) {
            throw OAuthServerException::invalidClient($request);
        }
        $this->assertClientMayUseGrant($client, $this->getIdentifier(), $logger, $authorizationRequest->getRedirectUri());
        $logger->debug("CustomAuthCodeGrant::validateAuthorizationRequest: validateAuthorizationRequest exit");
        return $authorizationRequest;
    }

    protected function validateRedirectUri(
        string $redirectUri,
        ClientEntityInterface $client,
        ServerRequestInterface $request
    ): void {
        try {
            // make sure we log the error so we have more details on what is going on here
            parent::validateRedirectUri($redirectUri, $client, $request);
        } catch (OAuthServerException $exception) {
            $this->logger()->error(
                "Invalid client detected.  Failed to validate redirect uri",
                ['exception' => $exception, 'redirectUri' => $redirectUri, 'client' => $client->getIdentifier()]
            );
            throw $exception;
        }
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
            $logger->debug('CustomAuthCodeGrant::getClientCredentials: Detected JWT client assertion, using asymmetric authentication');

            try {
                // Extract client ID from JWT
                $clientId = $this->jwtAuthService->extractClientIdFromJWT($request);
                $logger->debug("CustomAuthCodeGrant::getClientCredentials: Extracted client ID from JWT", ['client_id' => $clientId]);
            } catch (OAuthServerException $e) {
                $logger->error(
                    'CustomAuthCodeGrant::getClientCredentials: Failed to extract client ID from JWT',
                    ['error' => $e->getMessage(), 'hint' => $e->getHint()]
                );
                throw $e;
            }
            return [$clientId, null]; // No client secret for JWT authentication
        }

        // Fall back to traditional client secret authentication
        $logger->debug('CustomAuthCodeGrant::getClientCredentials: Using traditional client secret authentication');
        return parent::getClientCredentials($request);
    }

    protected function validateClient(ServerRequestInterface $request): ClientEntityInterface
    {
        $logger = $this->logger();
        $logger->debug("CustomAuthCodeGrant::validateClient start");

        // Check if JWT authentication service is available and request has JWT assertion
        if (isset($this->jwtAuthService) && $this->jwtAuthService->hasJWTClientAssertion($request)) {
            $logger->debug('CustomAuthCodeGrant::validateClient: Detected JWT client assertion, using asymmetric authentication');

            try {
                // Extract client ID from JWT
                $clientId = $this->jwtAuthService->extractClientIdFromJWT($request);

                // Get the client entity from repository
                $client = $this->clientRepository->getClientEntity($clientId);

                if (!($client instanceof ClientEntity)) {
                    $logger->error('CustomAuthCodeGrant::validateClient: Client not found or invalid type', ['client_id' => $clientId]);
                    throw OAuthServerException::invalidClient($request);
                }

                // Validate the JWT assertion
                $this->jwtAuthService->validateJWTClientAssertion($request, $client);

                // Validate redirect URI if provided
                $redirectUri = $this->getRequestParameter('redirect_uri', $request);
                if ($redirectUri !== null) {
                    $this->validateRedirectUri($redirectUri, $client, $request);
                }

                // fall through to the enabled and grant-type checks below: returning here skipped
                // them, so a disabled client could still exchange a code with private_key_jwt
                $logger->debug('CustomAuthCodeGrant::validateClient: JWT authentication successful', ['client_id' => $clientId]);
            } catch (OAuthServerException $e) {
                $logger->error(
                    'CustomAuthCodeGrant::validateClient: JWT authentication failed',
                    ['error' => $e->getMessage(), 'hint' => $e->getHint()]
                );
                throw $e;
            }
        } else {
            // Fall back to traditional client secret authentication
            $logger->debug('CustomAuthCodeGrant::validateClient: Using traditional client secret authentication');
            $client = parent::validateClient($request);
            if (!($client instanceof ClientEntity)) {
                // $client may be false / null / a non-ClientEntity, so
                // don't dereference it here. Log the client_id from the
                // request if we can get it.
                $logger->error(
                    "CustomAuthCodeGrant::validateClient: Client returned was not a valid ClientEntity",
                    ['client' => $this->getRequestParameter('client_id', $request, null)]
                );
                throw OAuthServerException::invalidClient($request);
            }
        }

        if (!$client->isEnabled()) {
            $this->logger()->error("CustomAuthCodeGrant::validateClient: Client {client} returned was not enabled", ['client' => $client->getIdentifier()]);
            throw OAuthServerException::invalidClient($request);
        }
        $this->assertClientMayUseGrant($client, $this->getIdentifier(), $logger);
        $this->logger()->debug("CustomAuthCodeGrant::validateClient exit");
        return $client;
    }

    /**
     * League skips validateClient() for public clients, so check here that one is still enabled.
     * It can have been disabled after it received its authorization code.
     *
     * @throws OAuthServerException
     */
    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL
    ): ResponseTypeInterface {
        [$clientId] = $this->getClientCredentials($request);
        if (!is_string($clientId)) {
            throw OAuthServerException::invalidClient($request);
        }
        $client = $this->getClientEntityOrFail($clientId, $request);
        if ($client instanceof ClientEntity && !$client->isConfidential() && !$client->isEnabled()) {
            $this->logger()->error('CustomAuthCodeGrant::respondToAccessTokenRequest: Public client {client} is not enabled', ['client' => $client->getIdentifier()]);
            throw OAuthServerException::invalidClient($request);
        }

        return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
    }

    /**
     * @param string|null $userIdentifier
     * @param ScopeEntityInterface[] $scopes
     */
    protected function issueAccessToken(
        DateInterval $accessTokenTTL,
        ClientEntityInterface $client,
        $userIdentifier,
        array $scopes = []
    ): AccessTokenEntityInterface {
        // League skips validateClient() for public clients. It has verified the
        // authorization code and PKCE by the time it reaches token issuance.
        if ($client instanceof ClientEntity && !$client->isConfidential()) {
            $this->assertClientMayUseGrant($client, $this->getIdentifier(), $this->logger());
        }

        return parent::issueAccessToken($accessTokenTTL, $client, $userIdentifier, $scopes);
    }

    /**
     * SMART ON FHIR spec FORBIDS server support of 'plain' code_challenge_method.
     *
     * @see https://build.fhir.org/ig/HL7/smart-app-launch/app-launch.html#considerations-for-pkce-support
     * Last Accessed on August 27th 11:09 AM
     * because of that we nearly duplicate the code_challenge_method check in the parent class and only support
     * the code_method_challenges supported by SMART ON FHIR.
     * @throws OAuthServerException
     */
    private function validateCodeChallengeMethod(ServerRequestInterface $request): void
    {

        $codeChallenge = $this->getQueryStringParameter('code_challenge', $request);
        if ($codeChallenge !== null) {
            $codeChallengeMethod = $this->getQueryStringParameter('code_challenge_method', $request, 'plain');

            if (array_key_exists($codeChallengeMethod, $this->openEMRCodeChallengeVerifiers) === false) {
                throw OAuthServerException::invalidRequest(
                    'code_challenge_method',
                    'Code challenge method must be one of ' . implode(', ', array_map(
                        fn($method): string => '`' . $method . '`',
                        array_keys($this->openEMRCodeChallengeVerifiers)
                    ))
                );
            }
        }
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
