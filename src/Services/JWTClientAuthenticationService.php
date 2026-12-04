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
use Lcobucci\JWT\Signer\Rsa\Sha384 as LcobucciRsaSha384;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\InvalidTokenStructure;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\UnsupportedHeaderFound;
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
     * Required JWT `alg` header value for SMART Backend Services /
     * RFC 7523 client assertions. Hardcoded so unrelated providers
     * can't downgrade to a weaker (or `none`) algorithm.
     */
    private const ALG_RS384 = 'RS384';

    /**
     * JWTClientAuthenticationService constructor
     *
     * @param non-empty-string $authTokenUrl The OAuth2 token endpoint URL to be used as audience
     * @param ClientRepositoryInterface $clientRepository Repository for client operations
     * @param JWTRepository $jwtRepository Repository for JWT tracking (replay prevention)
     * @param ClockInterface $clock Source of the current time for the JWT checks
     * @param LoggerInterface $logger Receives validation failures and replay warnings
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
         * Caches fetched JWKS documents across requests. Without it, every
         * client assertion from a client with a jwks_uri refetches its keys.
         */
        private readonly ?CacheInterface $jwksCache = null,
    ) {
    }


    /**
     * Allows the http client that retrieves jwks to be overridden.  Useful for unit testing
     * @param ClientInterface $client
     */
    public function setHttpClient(ClientInterface $client)
    {
        $this->httpClient = $client;
    }

    /**
     * Allows the http client that retrieves jwks to be overridden.  Useful for unit testing
     * @return ClientInterface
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
     * Build Guzzle options that cap a JWKS download at JsonWebKeySet::MAX_JWKS_BYTES.
     *
     * curl rejects a larger Content-Length before it reads the body. Every
     * request also writes into a sink that stops accepting bytes at the
     * limit, which makes curl abort the transfer with CURLE_WRITE_ERROR. The
     * sink sees the decoded body, so it also stops a body without
     * Content-Length on curl older than 8.4 and a compressed body that
     * expands past the limit, neither of which curl's own limit catches.
     *
     * @param array<int, mixed> $curlOptions additional curl options for the client
     * @return array{curl: array<int, mixed>, handler: HandlerStack}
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
            'curl' => [CURLOPT_MAXFILESIZE_LARGE => JsonWebKeySet::MAX_JWKS_BYTES] + $curlOptions,
            'handler' => $handler,
        ];
    }


    /**
     * Check if request contains JWT client assertion
     *
     * @param ServerRequestInterface $request
     * @return bool
     */
    public function hasJWTClientAssertion(ServerRequestInterface $request): bool
    {
        $params = (array) $request->getParsedBody();

        return !empty($params['client_assertion']) &&
            !empty($params['client_assertion_type']) &&
            $params['client_assertion_type'] === self::OAUTH_JWT_CLIENT_ASSERTION_TYPE;
    }

    /**
     * Extract client ID from JWT assertion without full validation
     * Used for initial client lookup
     *
     * @param ServerRequestInterface $request
     * @return non-empty-string Client ID
     * @throws OAuthServerException if the assertion is missing, malformed, or has no sub claim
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

            if (!$token instanceof Plain) {
                throw OAuthServerException::invalidClient($request);
            }

            $claims = $token->claims();

            // Both 'sub' and 'iss' should contain the client_id per RFC 7523
            $clientId = $claims->get('sub');

            if (!is_string($clientId) || $clientId === '') {
                $this->logger->error('JWT assertion missing required sub claim');
                throw OAuthServerException::invalidClient($request);
            }

            $this->logger->debug('Extracted client ID from JWT', ['client_id' => $clientId]);
            return $clientId;

        } catch (CannotDecodeContent | InvalidTokenStructure | UnsupportedHeaderFound $exception) {
            $this->logger->error(
                'Failed to parse JWT assertion',
                ['exception' => $exception->getMessage()]
            );
            throw OAuthServerException::invalidClient($request);
        }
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
        if (empty($client->getJwksUri()) && empty($client->getJwks())) {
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
        $storedJwksUri = (string) $client->getJwksUri();
        $pinResult = null;
        if ($storedJwksUri !== '') {
            $pinResult = $this->getJwksUriValidator()->validateAndPin($storedJwksUri);
            $rejectionReason = $pinResult['reason'];
            if ($rejectionReason !== null) {
                $clientIdForLog = is_scalar($clientId) ? (string) $clientId : '';
                $this->logger->error(
                    'Rejected persisted jwks_uri as unsafe outbound target',
                    [
                        'client_id' => $clientIdForLog,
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
                        $clientIdForLog,
                        $rejectionReason
                    )
                );
                throw OAuthServerException::invalidClient($request);
            }
        }

        $params = (array) $request->getParsedBody();
        $jwt = $params['client_assertion'] ?? '';
        if (!is_string($jwt) || $jwt === '') {
            $this->logger->error('JWT client assertion is missing or empty', ['client_id' => $clientId]);
            throw OAuthServerException::invalidClient($request);
        }
        if (!is_string($clientId) || $clientId === '') {
            $this->logger->error('Client identifier is missing or invalid');
            throw OAuthServerException::invalidClient($request);
        }

        try {
            // Get the JSON Web Key Set for signature validation. When the
            // validator returned resolved addresses (hostname URL, not an IP
            // literal), hand JsonWebKeySet a client whose curl transport is
            // pinned to those addresses so the connect step targets the same
            // IP the validator classified.
            $jwksClient = ($pinResult !== null && $pinResult['ips'] !== [])
                ? $this->buildPinnedHttpClient($pinResult)
                : $this->getHttpClient();
            $jsonWebKeySet = new JsonWebKeySet(
                $jwksClient,
                $client->getJwksUri(),
                $client->getJwks(),
                logger: $this->logger,
                cache: $this->jwksCache,
            );

            // Parse the JWT before constructing constraints. We need the
            // `kid` header to resolve the right JWK, which the lcobucci
            // Signer interface (verify(expected, payload, key)) can't
            // access — the key has to be pre-resolved at the call site.
            // (CWE-400. The previous
            // shape passed the JsonWebKeySet to a custom signer that
            // tried to read kid from its `$this->headers`, which is only
            // populated during signing — empty during verification — so
            // it fell through to the legacy `getJSONWebKey()` resolver
            // that bypassed the JWK size, use and alg caps.)
            $token = (new Parser(new JoseEncoder()))->parse($jwt);

            // The standard lcobucci Parser produces Plain (unencrypted
            // JWS) tokens; an encrypted JWT (JWE) would be a different
            // implementation. Treat anything else as a malformed
            // client assertion rather than letting it fall through to
            // OAuthLogContext::forJwtAssertion()'s Plain parameter,
            // which would TypeError in production (assert() is
            // optimized out under `assert.active=0`). Mirrors the
            // shape check already used in extractClientIdFromJWT.
            if (!$token instanceof Plain) {
                $this->logger->error(
                    'JWT client assertion is not a Plain (unencrypted) token',
                    ['client_id' => $clientId],
                );
                throw OAuthServerException::invalidClient($request);
            }

            // CWE-532, CWE-117 and CWE-400. The full
            // claims and headers come from an attacker-supplied JWT —
            // logging them dumped sensitive material to debug logs,
            // let an attacker forge log lines via control characters
            // in claim names, and amplified into giant log records
            // for huge JWTs. Route through OAuthLogContext for a
            // sanitized fingerprint (kid/alg/jti scalars stripped of
            // unsafe chars + capped lengths, plus the *names* of
            // claims and headers — never the values).
            $this->logger->debug(
                'Parsed JWT token',
                OAuthLogContext::forJwtAssertion($token, $clientId),
            );

            // Resolve the signing key through the hardened path. This
            // applies the JWK caps (RSA modulus / exponent
            // length, use=sig, alg-match) and the strict kid
            // matching. Returns a PEM that lcobucci's stock Sha384
            // signer accepts directly via Key\InMemory.
            $kid = $token->headers()->get('kid');
            $publicKey = (is_string($kid) && $kid !== '')
                ? $jsonWebKeySet->getSigningKeyAsPem($kid, self::ALG_RS384)
                : $this->resolveKeyWithoutKid($jsonWebKeySet, $clientId);

            // One frozen instant shared by PermissiveValidAt (for the iat/nbf/exp
            // window), the exact exp check below, and UniqueID (for the
            // replay-history "still within validity" lookup). UniqueID needs the
            // clock to compare against current time — not the token's own exp —
            // so a replay of the same token doesn't slip past the strict
            // `jti_exp > ?` filter on the stored row.
            $now = $this->clock->now();
            $clock = new FrozenClock($now);

            // Configure JWT validation per RFC 7523 Section 3
            $constraints = [
                // 1. Clock validation with 1 minute drift tolerance
                new PermissiveValidAt(
                    $clock,
                    new DateInterval('PT' . self::MAX_CLOCK_DRIFT_MINUTES . 'M')
                ),
                // 2. Signature validation using RS384 against the
                // pre-resolved PEM. Uses lcobucci's stock signer; the
                // legacy custom RsaSha384Signer was removed because it
                // couldn't access JWT headers during verification (see
                // pre-resolution comment above).
                new SignedWith(new LcobucciRsaSha384(), $publicKey),
                // 3. Issuer must be the client_id
                new IssuedBy($clientId),
                // 4. Audience must be the token endpoint
                new PermittedFor($this->authTokenUrl),
                // 5. JTI uniqueness check for replay prevention
                new UniqueID($this->jwtRepository, $clock, $clientId, $this->logger),
            ];

            // AI Generated - Start
            // Additional validations per SMART Backend Services
            $this->performAdditionalValidations($token, $clientId);

            try {
                // Note: @ suppresses phpseclib RSA validation notice that gets printed to screen
                @(new Validator())->assert($token, ...$constraints);
            } catch (RequiredConstraintsViolated $exception) {
                // Log a sanitized fingerprint, not the raw claims. The
                // exception and expected_audience say why validation
                // failed; the fingerprint shows the token's shape without
                // the attacker-controlled values.
                $this->logger->error(
                    'JWT failed validation constraints',
                    array_merge(
                        OAuthLogContext::forJwtAssertion($token, $clientId),
                        [
                            'exception' => $exception,
                            'expected_audience' => $this->authTokenUrl,
                        ],
                    ),
                );

                throw $this->clientAuthenticationFailed($request);
            }
            // AI Generated - End

            // PermissiveValidAt applies its drift tolerance to exp as well as
            // nbf and iat. The tolerance is for nbf and iat only: an assertion
            // is expired from its exp onward.
            if ($token->isExpired($now)) {
                $this->logger->error(
                    'JWT client assertion has expired',
                    OAuthLogContext::forJwtAssertion($token, $clientId),
                );
                throw $this->clientAuthenticationFailed($request);
            }

            // Save JTI to prevent replay attacks
            $this->saveJwtHistory($token, $clientId);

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
     * The response for a client assertion that fails validation.
     *
     * Per ONC Inferno requirements, this uses status 400 instead of 401.
     */
    private function clientAuthenticationFailed(ServerRequestInterface $request): OAuthServerException
    {
        $exception = new OAuthServerException('Client authentication failed', 4, 'invalid_client', 400);
        $exception->setServerRequest($request);
        return $exception;
    }

    /**
     * Perform additional SMART-specific validations
     *
     * @param Token $token
     * @param string $clientId
     * @throws OAuthServerException
     */
    private function performAdditionalValidations(Token $token, string $clientId): void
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

        // Require `exp` outright. RFC 7523 §3.4 lists it as a MUST for
        // client-assertion JWTs. Beyond spec compliance, accepting a JWT
        // without `exp` would store `jti_exp = NULL` in jwt_grant_history,
        // and the replay-lookup filter `jti_exp > ?` excludes NULL rows
        // (SQL: `NULL > x` is NULL, not true) — letting the same assertion
        // be replayed forever. Reject before saveJwtHistory() so the
        // storage layer never sees a NULL exp from this path.
        $exp = $claims->get('exp');
        if (!$exp instanceof \DateTimeInterface) {
            $this->logger->error('JWT client assertion missing required exp claim');
            throw OAuthServerException::invalidRequest('client_assertion', 'Missing exp claim');
        }

        // Check expiration is not too far in future (24 hours max per SMART spec)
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
     * Save JWT information for replay prevention
     *
     * @param Plain $token
     * @param string $clientId
     * @throws OAuthServerException
     */
    private function saveJwtHistory(Plain $token, string $clientId): void
    {
        try {
            $expClaim = $token->claims()->get('exp');
            $jti = $token->claims()->get('jti');
            if (!$expClaim instanceof \DateTimeInterface || !is_string($jti)) {
                // performAdditionalValidations() already required both
                // claims; a non-string jti is malformed, so fail closed.
                throw OAuthServerException::invalidRequest('client_assertion', 'Invalid exp or jti claim');
            }
            $exp = $expClaim->getTimestamp();

            // saveJwtHistory uses INSERT IGNORE against the UNIQUE KEY on
            // jwt_grant_history (client_id, jti) and returns false when the unique
            // constraint blocked the row — a concurrent client-assertion
            // submission slipped past UniqueID::assert()'s SELECT and
            // already inserted. Treat as replay (fail closed).
            $inserted = $this->jwtRepository->saveJwtHistory($jti, $clientId, $exp);
            if (!$inserted) {
                $this->logger->error(
                    'JWT client assertion replay detected via uq_client_jti_hash race-victim signal',
                    OAuthLogContext::forJwtAssertion($token, $clientId),
                );
                $oauthException = new OAuthServerException(
                    'Client authentication failed',
                    4,
                    'invalid_client',
                    400,
                );
                throw $oauthException;
            }

            $this->logger->debug(
                'Saved JWT history for replay prevention',
                ['client_id' => $clientId, 'jti' => $jti, 'exp' => $exp]
            );

        } catch (SqlQueryException $exception) {
            $this->logger->error(
                'Failed to save JWT history',
                ['client_id' => $clientId, 'exception' => $exception->getMessage()]
            );
            throw OAuthServerException::serverError('Server error occurred while processing JWT');
        }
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
