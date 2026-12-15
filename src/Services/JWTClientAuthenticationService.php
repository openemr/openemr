<?php

/**
 * JWTClientAuthenticationService handles JWT-based client authentication for OAuth2 flows
 * Implements RFC 7523 and SMART Backend Services specifications
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Public Domain for portions marked as AI Generated which were created with the assistance of Claude.AI and Microsoft Copilot
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use DateInterval;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Encoding\CannotDecodeContent;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\InvalidTokenStructure;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\UnsupportedHeaderFound;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermissiveValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\Validation\UniqueID;
use OpenEMR\Common\Auth\OpenIDConnect\Logging\OAuthLogContext;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

// AI Generated - Start
class JWTClientAuthenticationService
{
    /**
     * The required value for the jwt assertion type
     */
    const OAUTH_JWT_CLIENT_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

    /**
     * Maximum allowed JWT expiration time (24 hours as per SMART spec)
     */
    const MAX_JWT_EXPIRATION_HOURS = 24;

    /**
     * Maximum allowed clock drift (1 minute)
     */
    const MAX_CLOCK_DRIFT_MINUTES = 1;

    /**
     * Seconds a jwks_uri download may spend connecting (DNS, TCP and TLS).
     */
    public const JWKS_CONNECT_TIMEOUT_SECONDS = 3;

    /**
     * Seconds a whole jwks_uri download may take, connecting included.
     */
    public const JWKS_TIMEOUT_SECONDS = 5;

    /**
     * The only signing algorithm accepted for client assertions (SMART Backend Services).
     */
    private const ALG_RS384 = 'RS384';

    /**
     * JWTClientAuthenticationService constructor
     *
     * @param non-empty-string $authTokenUrl The OAuth2 token endpoint URL to be used as audience
     * @param ClientRepositoryInterface $clientRepository Repository for client operations
     * @param JWTRepository $jwtRepository Repository for JWT tracking (replay prevention)
     * @param ClockInterface $clock Clock for time-based claim checks
     * @param LoggerInterface $logger Receives validation failures and debug traces
     * @param ClientInterface|null $httpClient HTTP client for fetching JWKS
     */
    public function __construct(
        private readonly string $authTokenUrl,
        private readonly ClientRepositoryInterface $clientRepository,
        private readonly JWTRepository $jwtRepository,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        /**
         * The http client that retrieves JWK URIs
         */
        private ?ClientInterface $httpClient = null,
        /**
         * Caches key sets fetched from a client's jwks_uri. Without it, every
         * assertion from such a client fetches its keys.
         */
        private readonly ?CacheInterface $jwksCache = null,
        /**
         * Lets one worker at a time refetch a cached key set for an unknown kid.
         * Without it, an unknown kid never refetches a cached set.
         */
        private readonly ?ClaimStoreInterface $jwksRefreshClaims = null,
    ) {
    }


    /**
     * Allows the http client that retrieves jwks to be overridden.  Useful for unit testing
     * @param ClientInterface $client
     */
    public function setHttpClient(ClientInterface $client): void
    {
        $this->httpClient = $client;
    }

    /**
     * Allows the http client that retrieves jwks to be overridden.  Useful for unit testing
     */
    public function getHttpClient(): ClientInterface
    {
        $this->httpClient ??= new Client(self::jwksClientConfig());
        return $this->httpClient;
    }

    /**
     * @var SsrfSafeUrlValidator|null Additional validator applied to
     * jwks_uri values loaded from storage before they are handed to
     * JsonWebKeySet. Overridable for unit testing.
     */
    private ?SsrfSafeUrlValidator $jwksUriValidator = null;

    /**
     * Override the outbound-URL validator applied to persisted jwks_uri values.
     * Useful for unit testing.
     */
    public function setJwksUriValidator(SsrfSafeUrlValidator $validator): void
    {
        $this->jwksUriValidator = $validator;
    }

    public function getJwksUriValidator(): SsrfSafeUrlValidator
    {
        // Https-only allowlist for jwks_uri fetch; matches the
        // registration-write-path allowlist (see
        // AuthorizationController::clientRegistration) so relaxing
        // one path does not open the other.
        $this->jwksUriValidator ??= new SsrfSafeUrlValidator(['https']);
        return $this->jwksUriValidator;
    }

    /**
     * Build a per-request Guzzle client whose curl transport binds the JWKS
     * hostname to the addresses that passed validation. Uses CURLOPT_RESOLVE
     * so the outbound TCP connect targets the same IP the validator saw,
     * while the TLS SNI and Host header keep the original hostname (so
     * certificate validation and virtual hosting continue to work).
     *
     * Overridable so isolated tests can substitute a client without exercising
     * the real Guzzle curl handler.
     *
     * @param array{reason: string|null, host: string, port: int, scheme: string, ips: list<string>} $pin
     */
    protected function buildPinnedHttpClient(array $pin): ClientInterface
    {
        $resolveEntries = [];
        foreach ($pin['ips'] as $ip) {
            $resolveEntries[] = sprintf('%s:%d:%s', $pin['host'], $pin['port'], $ip);
        }
        return new Client(self::jwksClientConfig([CURLOPT_RESOLVE => $resolveEntries]));
    }

    /**
     * Build Guzzle options that cap a JWKS download at JsonWebKeySet::MAX_JWKS_BYTES
     * and at JWKS_TIMEOUT_SECONDS.
     *
     * curl rejects a larger Content-Length before it reads the body. Every
     * request also writes into a sink that stops accepting bytes at the
     * limit, which makes curl abort the transfer with CURLE_WRITE_ERROR. The
     * sink sees the decoded body, so it also stops a body without
     * Content-Length on curl older than 8.4 and a compressed body that
     * expands past the limit, neither of which curl's own limit catches.
     *
     * The overall timeout also covers reading the body, so it stops a server
     * that sends the body slowly. Guzzle's read_timeout would not: it applies
     * only to streamed bodies.
     *
     * The client always connects directly. A proxy named in the environment
     * would resolve the host itself and ignore a CURLOPT_RESOLVE pin.
     *
     * @param array<int, mixed> $curlOptions additional curl options for the client
     * @return array{connect_timeout: int, timeout: int, curl: array<int, mixed>, handler: HandlerStack, proxy: string}
     */
    private static function jwksClientConfig(array $curlOptions = []): array
    {
        $handler = HandlerStack::create();
        $handler->push(
            static fn (callable $next): callable => static function (RequestInterface $request, array $options) use ($next): mixed {
                $options['sink'] = new DroppingStream(Utils::streamFor(), JsonWebKeySet::MAX_JWKS_BYTES);
                return $next($request, $options);
            },
            'jwks_size_limit',
        );
        return [
            'connect_timeout' => self::JWKS_CONNECT_TIMEOUT_SECONDS,
            'timeout' => self::JWKS_TIMEOUT_SECONDS,
            'curl' => [CURLOPT_MAXFILESIZE_LARGE => JsonWebKeySet::MAX_JWKS_BYTES] + $curlOptions,
            'handler' => $handler,
            'proxy' => '',
        ];
    }


    /**
     * Check if request contains JWT client assertion
     *
     * @param ServerRequestInterface $request
     */
    public function hasJWTClientAssertion(ServerRequestInterface $request): bool
    {
        $params = (array) $request->getParsedBody();

        $assertion = $params['client_assertion'] ?? null;

        return is_string($assertion)
            && $assertion !== ''
            && ($params['client_assertion_type'] ?? null) === self::OAUTH_JWT_CLIENT_ASSERTION_TYPE;
    }

    /**
     * Extract client ID from JWT assertion without full validation
     * Used for initial client lookup
     *
     * @param ServerRequestInterface $request
     * @return non-empty-string Client ID from the sub claim
     * @throws OAuthServerException
     */
    public function extractClientIdFromJWT(ServerRequestInterface $request): string
    {
        $params = (array) $request->getParsedBody();
        $assertionType = $params['client_assertion_type'] ?? '';
        $jwt = $params['client_assertion'] ?? '';

        if ($assertionType !== self::OAUTH_JWT_CLIENT_ASSERTION_TYPE) {
            throw OAuthServerException::invalidRequest(
                'client_assertion_type',
                'Assertion type must be ' . self::OAUTH_JWT_CLIENT_ASSERTION_TYPE
            );
        }

        if (!is_string($jwt) || $jwt === '') {
            throw OAuthServerException::invalidRequest('client_assertion', 'Client assertion is required');
        }

        try {
            $token = (new Parser(new JoseEncoder()))->parse($jwt);
        } catch (CannotDecodeContent | InvalidTokenStructure | UnsupportedHeaderFound $exception) {
            $this->logger->error(
                'Failed to parse JWT assertion',
                ['exception' => $exception->getMessage()]
            );
            throw OAuthServerException::invalidClient($request);
        }

        if (!$token instanceof UnencryptedToken) {
            throw OAuthServerException::invalidClient($request);
        }

        // Both 'sub' and 'iss' should contain the client_id per RFC 7523
        $clientId = $token->claims()->get('sub');

        if (!is_string($clientId) || $clientId === '') {
            $this->logger->error('JWT assertion missing required sub claim');
            throw OAuthServerException::invalidClient($request);
        }

        // RFC 7521 section 4.2: a client_id sent alongside the assertion must name the same client.
        $requestClientId = $params['client_id'] ?? null;
        if ($requestClientId !== null && $requestClientId !== '' && $requestClientId !== $clientId) {
            $this->logger->error('Request client_id does not match the JWT assertion subject', ['client_id' => $clientId]);
            throw OAuthServerException::invalidClient($request);
        }

        $this->logger->debug('Extracted client ID from JWT', ['client_id' => $clientId]);
        return $clientId;
    }
    // AI Generated - End

    /**
     * Validate JWT client assertion according to RFC 7523 and SMART specifications
     *
     * @param ServerRequestInterface $request
     * @param ClientEntity $client The client entity to validate against
     * @return Token The validated token
     * @throws OAuthServerException If validation fails
     */
    public function validateJWTClientAssertion(
        ServerRequestInterface $request,
        ClientEntity $client
    ): Token {
        $clientId = $client->getIdentifier();
        if (!is_string($clientId) || $clientId === '') {
            $this->logger->error('Client has no usable identifier');
            throw OAuthServerException::invalidClient($request);
        }


        // @see https://tools.ietf.org/html/rfc7523#section-3

        // 1. iss claim required && must match iss URI of sender application
        // 2.B sub claim required && must match client id
        // 3. aud claim required && must match this oauth2 server.  Token endpoint may be used.  This value needs to
        // be communicated out of band to registering applications (put in SMART App registration page
        // 4. exp claim required && must be > (current time - skew time[60seconds]).
        //      OPTIONAL choice reject extended period exp claim.  OpenEMR choice set to 24 hours
        // 5. nbf claim if sent must be < (current time) or REJECT
        // 6. iat claim if sent may be rejected.  OpenEMR choice set to 5 minutes
        // 7. jti claim represents id of the web token, may be stored and checked against to prevent replay attacks
        // 8. has other claims
        // 9. MAC signature verification or REJECT
        // MAC signature needs to use ES384 or RS384 signature verification @see https://tools.ietf.org/html/rfc7518
        //
        // 10. Reject any other invalid JWT per RFC 7519

        // @see https://tools.ietf.org/html/rfc7523#section-3.2
        // IF ERROR set "error" parameter to "invalid_client" use "error_description" or "error_uri" to provide error
        // information

        // Check if client is enabled
        if (!$client->isEnabled()) {
            $this->logger->error('Client is not enabled', ['client_id' => $clientId]);
            throw OAuthServerException::invalidClient($request);
        }

        // Check if client has JWKS configured
        $storedJwksUri = $client->getJwksUri() ?? '';
        if ($storedJwksUri === '' && ($client->getJwks() ?? '') === '') {
            $this->logger->error('Client has no JWKS or JWKS URI configured', ['client_id' => $clientId]);
            throw OAuthServerException::invalidClient($request);
        }

        // Additional outbound-URL check on the persisted jwks_uri. The write
        // path (AuthorizationController::clientRegistration) validates on
        // registration, but a client row may pre-date that check or have been
        // mutated out-of-band, so we re-validate before every outbound fetch.
        // Reject-and-audit rather than fetching a URL that resolves into
        // internal / metadata address space. validateAndPin() also returns
        // the resolved addresses so the subsequent fetch can bind to the
        // same IP the check saw, closing the gap between validate() and the
        // connect step.
        //
        // JsonWebKeySet calls this factory only when it has to fetch. A set
        // served from the cache needs no DNS lookup, so an outage at the
        // client's DNS doesn't fail assertions the cached keys can verify.
        $jwksClientFactory = function () use ($storedJwksUri, $clientId, $request): ClientInterface {
            $pinResult = $this->getJwksUriValidator()->validateAndPin($storedJwksUri);
            $rejectionReason = $pinResult['reason'];
            if ($rejectionReason !== null) {
                $this->logger->error(
                    'Rejected persisted jwks_uri as unsafe outbound target',
                    [
                        'client_id' => $clientId,
                        'reason' => $rejectionReason,
                    ]
                );
                EventAuditLogger::getInstance()->newEvent(
                    'oauth-jwks-uri-rejected',
                    '',
                    '',
                    0,
                    sprintf(
                        'jwks_uri rejected at read path for client_id=%s: %s',
                        $clientId,
                        $rejectionReason
                    )
                );
                throw OAuthServerException::invalidClient($request);
            }

            // When the validator returned resolved addresses (hostname URL,
            // not an IP literal), pin curl to those addresses so the connect
            // step targets the same IP the validator classified.
            return $pinResult['ips'] === []
                ? $this->getHttpClient()
                : $this->buildPinnedHttpClient($pinResult);
        };

        $params = (array) $request->getParsedBody();
        $jwt = $params['client_assertion'] ?? '';

        // lcobucci/jwt 5 types the assertion as a non-empty string.
        // Check it before fetching the client's JWKS.
        if (!is_string($jwt) || $jwt === '') {
            throw OAuthServerException::invalidClient($request);
        }

        try {
            // Parse the JWT
            $token = (new Parser(new JoseEncoder()))->parse($jwt);
            if (!$token instanceof UnencryptedToken) {
                throw OAuthServerException::invalidClient($request);
            }

            $this->logger->debug('Parsed JWT token', OAuthLogContext::forJwtAssertion($token, $clientId));

            // SignedWith checks alg too, but key selection runs first and would
            // turn a wrong alg into a 401 when the JWK declares that alg.
            $headers = $token->headers();
            if ($headers->get('alg') !== self::ALG_RS384) {
                throw $this->constraintViolation($request, $token, $clientId, 'Token signer mismatch');
            }

            $kid = null;
            if ($headers->has('kid')) {
                $kid = $headers->get('kid');
                // RFC 7515 section 4.1.4 makes kid a string. Reject a malformed kid
                // instead of letting it take the kid-less fallback.
                if (!is_string($kid) || $kid === '') {
                    throw new JWKValidatorException('JWT kid header must be a non-empty string');
                }
            }

            // Get the JSON Web Key Set for signature validation.
            $jsonWebKeySet = new JsonWebKeySet(
                $jwksClientFactory,
                $client->getJwksUri(),
                $client->getJwks(),
                $this->logger,
                // A kid-less lookup never refetches a cached set, so a kid-less
                // token reads a fresh one; a cached set would hide a rotated key.
                $kid === null ? null : $this->jwksCache,
                refreshClaims: $this->jwksRefreshClaims,
            );

            // Pick the verification key by the token's kid header before validating.
            $publicKey = $kid === null
                ? $this->resolveKeyWithoutKid($jsonWebKeySet, $clientId)
                : $jsonWebKeySet->getSigningKeyAsPem($kid, self::ALG_RS384);

            // PermissiveValidAt and the exp check below read one instant, so the
            // assertion can't expire between the two.
            $now = $this->clock->now();

            // Configure JWT validation per RFC 7523 Section 3
            $constraints = [
                // 1. Clock validation with 1 minute drift tolerance; exp is required
                new PermissiveValidAt(
                    new FrozenClock($now),
                    new DateInterval('PT' . self::MAX_CLOCK_DRIFT_MINUTES . 'M')
                ),
                // 2. Signature validation using RS384; SignedWith also requires the header alg to be RS384
                new SignedWith(new Sha384(), $publicKey),
                // 3. Issuer must be the client_id
                new IssuedBy($clientId),
                // 4. Audience must be the token endpoint
                new PermittedFor($this->authTokenUrl),
                // 5. JTI uniqueness check for replay prevention
                new UniqueID($this->jwtRepository, $this->clock, $this->logger),
            ];

            // AI Generated - Start
            // Additional validations per SMART Backend Services
            $this->performAdditionalValidations($token, $clientId);

            // Validate all constraints
            try {
                // Note: @ suppresses phpseclib RSA validation notice that gets printed to screen
                @(new Validator())->assert($token, ...$constraints);
            } catch (RequiredConstraintsViolated $exception) {
                throw $this->constraintViolation($request, $token, $clientId, $exception->getMessage());
            }
            // AI Generated - End

            // PermissiveValidAt applies its drift tolerance to exp as well as to
            // nbf and iat. Only nbf and iat need it: an assertion is expired
            // from its exp onward.
            if ($token->isExpired($now)) {
                throw $this->constraintViolation($request, $token, $clientId, 'The token is expired');
            }

            // Save JTI to prevent replay attacks
            $this->saveJwtHistory($request, $token, $clientId);

            $this->logger->debug('JWT client assertion validated successfully', ['client_id' => $clientId]);

            return $token;

        } catch (CannotDecodeContent | InvalidTokenStructure | UnsupportedHeaderFound $exception) {
            $this->logger->error(
                'Failed to parse JWT token',
                ['client_id' => $clientId, 'exception' => $exception->getMessage()]
            );
            throw OAuthServerException::invalidClient($request);
        } catch (JWKValidatorException | \InvalidArgumentException $exception) {
            $this->logger->error(
                'Failed to retrieve or validate JWK for client',
                ['client_id' => $clientId, 'exception' => $exception->getMessage()]
            );
            throw OAuthServerException::invalidClient($request);
        }
    }

    /**
     * Resolve the signing key for an assertion that has no kid header.
     *
     * SMART Backend Services requires kid, but clients registered before it was
     * enforced omit it. Accept those while the JWKS holds exactly one usable key,
     * and warn so operators can update the client before kid becomes mandatory.
     *
     * @throws JWKValidatorException When the JWKS does not identify a single signing key.
     */
    private function resolveKeyWithoutKid(JsonWebKeySet $jsonWebKeySet, string $clientId): InMemory
    {
        $publicKey = $jsonWebKeySet->getSoleSigningKeyAsPem(self::ALG_RS384);
        $this->logger->warning(
            'JWT client assertion has no kid header; a future release will reject it',
            ['client_id' => $clientId],
        );
        return $publicKey;
    }

    /**
     * Log and build the error for an assertion that fails a validation constraint.
     *
     * Per ONC Inferno requirements, this uses status 400 instead of 401.
     */
    private function constraintViolation(
        ServerRequestInterface $request,
        UnencryptedToken $token,
        string $clientId,
        string $reason,
    ): OAuthServerException {
        $this->logger->error(
            'JWT failed validation constraints',
            [
                ...OAuthLogContext::forJwtAssertion($token, $clientId),
                'exception' => $reason,
                'expected_audience' => $this->authTokenUrl,
            ]
        );

        $oauthException = new OAuthServerException(
            'Client authentication failed',
            4,
            'invalid_client',
            400
        );
        $oauthException->setServerRequest($request);
        return $oauthException;
    }

    /**
     * Perform additional SMART-specific validations
     *
     * @param UnencryptedToken $token
     * @param string $clientId
     * @throws OAuthServerException
     */
    private function performAdditionalValidations(UnencryptedToken $token, string $clientId): void
    {
        $claims = $token->claims();

        // Verify 'sub' claim matches client_id (RFC 7523 requirement)
        $sub = $claims->get('sub');
        if ($sub !== $clientId) {
            $this->logger->error(
                'JWT sub claim does not match client_id',
                ['sub' => $sub, 'client_id' => $clientId]
            );
            throw OAuthServerException::invalidRequest('client_assertion', 'Invalid subject claim');
        }

        // Verify 'iss' claim matches client_id (SMART requirement)
        $iss = $claims->get('iss');
        if ($iss !== $clientId) {
            $this->logger->error(
                'JWT iss claim does not match client_id',
                ['iss' => $iss, 'client_id' => $clientId]
            );
            throw OAuthServerException::invalidRequest('client_assertion', 'Invalid issuer claim');
        }

        // Check expiration is not too far in future (24 hours max per SMART spec).
        // This runs before the Validator, so PermissiveValidAt has not yet rejected a missing exp.
        $exp = $claims->get('exp');
        if ($exp instanceof \DateTimeInterface) {
            $maxExp = $this->clock->now()->add(
                new DateInterval('PT' . self::MAX_JWT_EXPIRATION_HOURS . 'H')
            );
            if ($exp > $maxExp) {
                $this->logger->error(
                    'JWT expiration exceeds maximum allowed time',
                    ['exp' => $exp->format('c'), 'max_exp' => $maxExp->format('c')]
                );
                throw OAuthServerException::invalidRequest(
                    'client_assertion',
                    'Token expiration exceeds maximum allowed time'
                );
            }
        }

        // Check 'iat' (issued at) is not too old (5 minutes)
        $iat = $claims->get('iat');
        if ($iat instanceof \DateTimeInterface) {
            $minIat = $this->clock->now()->sub(new DateInterval('PT5M'));
            if ($iat < $minIat) {
                $this->logger->error(
                    'JWT issued too far in the past',
                    ['iat' => $iat->format('c'), 'min_iat' => $minIat->format('c')]
                );
                throw OAuthServerException::invalidRequest(
                    'client_assertion',
                    'Token issued too far in the past'
                );
            }
        }

        // JTI (JWT ID) is required for replay prevention
        if (!$claims->has('jti')) {
            $this->logger->error('JWT missing required jti claim');
            throw OAuthServerException::invalidRequest('client_assertion', 'Missing jti claim');
        }
    }

    /**
     * Record the assertion's jti so the client cannot use it again.
     *
     * @throws OAuthServerException
     */
    private function saveJwtHistory(ServerRequestInterface $request, UnencryptedToken $token, string $clientId): void
    {
        $expClaim = $token->claims()->get('exp');
        // PermissiveValidAt has already rejected any assertion without exp.
        if (!$expClaim instanceof \DateTimeInterface) {
            throw new \LogicException('Validated client assertion has no exp claim');
        }
        $exp = $expClaim->getTimestamp();
        $jti = $token->claims()->get('jti');
        // UniqueID has already rejected a missing, empty or non-string jti.
        if (!is_string($jti)) {
            throw new \LogicException('Validated client assertion has no string jti claim');
        }

        try {
            $inserted = $this->jwtRepository->saveJwtHistory($jti, $clientId, $exp);
        } catch (SqlQueryException $exception) {
            $this->logger->error(
                'Failed to save JWT history',
                ['client_id' => $clientId, 'exception' => $exception->getMessage()]
            );
            throw OAuthServerException::serverError('Server error occurred while processing JWT');
        }
        // A concurrent request with the same jti recorded it first.
        if (!$inserted) {
            throw $this->constraintViolation($request, $token, $clientId, 'jti claim has already been used');
        }

        $this->logger->debug(
            'Saved JWT history for replay prevention',
            ['client_id' => $clientId, 'jti' => $jti, 'exp' => $exp]
        );
    }

    /**
     * Validate client using either JWT assertion or traditional client secret
     * This is a convenience method for endpoints that support both authentication methods
     *
     * @param ServerRequestInterface $request
     * @return ClientEntity The validated client
     * @throws OAuthServerException
     */
    public function validateClient(ServerRequestInterface $request): ClientEntity
    {
        // Check if JWT assertion is present
        if ($this->hasJWTClientAssertion($request)) {
            // Extract client ID from JWT
            $clientId = $this->extractClientIdFromJWT($request);

            // Get the client entity
            $client = $this->clientRepository->getClientEntity($clientId);

            if (!($client instanceof ClientEntity)) {
                $this->logger->error('Client not found or invalid type', ['client_id' => $clientId]);
                throw OAuthServerException::invalidClient($request);
            }

            // Validate the JWT assertion
            $this->validateJWTClientAssertion($request, $client);

            return $client;
        }

        // Fall back to traditional client secret validation
        // This would need to be implemented based on your existing logic
        throw OAuthServerException::invalidRequest(
            'client_assertion',
            'Client authentication required'
        );
    }
}
// AI Generated - End
