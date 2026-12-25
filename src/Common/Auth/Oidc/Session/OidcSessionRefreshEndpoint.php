<?php

/**
 * Entry point for an OIDC session refresh: a provider module's refresh URL
 * passes the request here and sends the response back.
 *
 * Builds the refresh pipeline with an SSRF-safe HTTP client, so it fetches
 * the provider's discovery document and keys only from public https
 * addresses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\Oidc\Audit\DatabaseOidcRefreshAuditLogger;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Auth\Oidc\Identity\MinimalClaimMapper;
use OpenEMR\Common\Auth\Oidc\Token\JwksSigningKeyProvider;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\OidcValidationParameters;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Http\SsrfSafeHttpClient;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class OidcSessionRefreshEndpoint
{
    private OidcSessionRefreshHandler $handler;

    /** @var \Closure(): bool */
    private \Closure $isSessionExpired;

    /**
     * Collaborators left null come from the service container.
     *
     * @param list<string> $crossHostJwksHosts hosts trusted to serve a jwks_uri for an issuer on another host
     * @param non-negative-int $clockSkewSeconds leeway for the token's exp, nbf and iat
     * @param ?\Closure(): bool $isSessionExpired whether the signed-in session has timed out; defaults to the session tracker
     */
    public function __construct(
        OEGlobalsBag $globals,
        array $crossHostJwksHosts = [],
        int $clockSkewSeconds = OidcValidationParameters::DEFAULT_CLOCK_SKEW_SECONDS,
        ?GuzzleClientInterface $httpClient = null,
        ?CacheInterface $cache = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        ?EventAuditLogger $auditLogger = null,
        ?\Closure $isSessionExpired = null,
        ?ClaimStoreInterface $claimStore = null,
    ) {
        $cache ??= ServiceContainer::getCache();
        $clock ??= ServiceContainer::getClock();
        $auditLogger ??= EventAuditLogger::getInstance();
        $revocationService = new TokenRevocationService($auditLogger);
        $ssrfSafeClient = new SsrfSafeHttpClient(
            $httpClient ?? ServiceContainer::getGuzzle(),
            new SsrfSafeUrlValidator(['https']),
            JsonWebKeySet::MAX_JWKS_BYTES,
        );

        $this->handler = new OidcSessionRefreshHandler(
            new OidcTokenValidator(
                new JwksSigningKeyProvider(
                    $ssrfSafeClient,
                    $cache,
                    $logger ?? ServiceContainer::getLogger(),
                    $claimStore ?? ServiceContainer::getClaimStore(),
                ),
                new MinimalClaimMapper(),
                $clock,
                new JWTRepository(),
                $revocationService,
            ),
            new OidcDiscoveryClient($ssrfSafeClient, $cache, $crossHostJwksHosts),
            $revocationService,
            new LocalOidcAccountPolicy(new ExternalIdentityRepository()),
            new DatabaseOidcRefreshAuditLogger($auditLogger),
            $globals->getKernel()->getEventDispatcher(),
            $clock,
            $clockSkewSeconds,
        );
        $this->isSessionExpired = $isSessionExpired ?? SessionTracker::isSessionExpired(...);
    }

    /**
     * @param ?string $csrfToken the posted csrf_token_form value
     * @param ?string $idToken the posted oidc_id_token value
     */
    public function handle(SessionInterface $session, ?string $csrfToken, ?string $idToken): JsonResponse
    {
        if (($this->isSessionExpired)()) {
            return new JsonResponse(['error' => 'session_expired'], Response::HTTP_UNAUTHORIZED);
        }

        $result = $this->handler->handle($session, $csrfToken, $idToken);

        return new JsonResponse($result->body, $result->httpStatus);
    }
}
