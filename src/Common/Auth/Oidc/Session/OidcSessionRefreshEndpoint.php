<?php

/**
 * HTTP layer of OIDC session refresh.
 *
 * Handles the request pre-conditions (session checks, CSRF, rate limiting,
 * input), delegates the token work to {@see OidcSessionRefreshHandler}, and
 * turns the result into a JSON response. The page that serves the endpoint
 * (for example a sign-in module's own refresh URL) only bootstraps OpenEMR,
 * calls {@see self::handle()}, and sends the response.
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

use GuzzleHttp\Client;
use Lcobucci\Clock\SystemClock;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\Oidc\Audit\DatabaseOidcRefreshAuditLogger;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcUrlValidator;
use OpenEMR\Common\Auth\Oidc\Discovery\SsrfSafeHttpClient;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Auth\Oidc\Identity\MinimalClaimMapper;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class OidcSessionRefreshEndpoint
{
    public function __construct(
        private OEGlobalsBag $globals,
    ) {
    }

    /**
     * @param string|null $csrfToken The posted `csrf_token_form` value
     * @param string|null $idToken The posted `oidc_id_token` value
     */
    public function handle(SessionInterface $session, ?string $csrfToken, ?string $idToken): JsonResponse
    {
        if (SessionTracker::isSessionExpired()) {
            return self::error(401, 'session_expired');
        }

        if (!OidcSessionHelper::isOidcSession()) {
            return self::error(400, 'not_oidc_session');
        }

        if (OidcSessionHelper::isRefreshOnCooldown(time())) {
            return self::error(429, 'too_many_requests');
        }

        $username = is_string($session->get('authUser')) ? $session->get('authUser') : '';

        // A revoked session token must not be traded for a fresh one: the new
        // token carries a different revocation key, so the revocation would
        // never match again.
        if (OidcSessionHelper::isTokenRevoked(new TokenRevocationService())) {
            EventAuditLogger::getInstance()->newEvent(
                'login',
                $username,
                '',
                0,
                'OIDC refresh denied: session token revoked',
            );
            return self::error(401, 'token_revoked');
        }
        $rawUserId = $session->get('authUserID');
        $sessionUserId = is_numeric($rawUserId) ? (int) $rawUserId : 0;

        // A session that never rendered a page has no CSRF key, and
        // verifyCsrfToken throws; treat that as a failed check.
        try {
            $csrfOk = CsrfUtils::verifyCsrfToken($csrfToken ?? '', $session);
        } catch (\RuntimeException) {
            $csrfOk = false;
        }
        if (!$csrfOk) {
            EventAuditLogger::getInstance()->newEvent(
                'login',
                $username,
                '',
                0,
                'OIDC refresh failed: CSRF verification',
            );
            return self::error(403, 'csrf_failed');
        }

        if ($idToken === null || $idToken === '') {
            return self::error(400, 'missing_token');
        }

        $sessionIssuer = OidcSessionHelper::getIssuer();
        $sessionAudience = OidcSessionHelper::getAudience();
        $sessionSubject = OidcSessionHelper::getSubject();
        if (
            $sessionIssuer === null || $sessionIssuer === ''
            || $sessionAudience === null || $sessionAudience === ''
            || $sessionSubject === null || $sessionSubject === ''
        ) {
            return self::error(400, 'not_oidc_session');
        }

        $handler = $this->buildHandler();

        // CWE-400. Record the attempt before running the
        // handler, so failed attempts also feed the cooldown gate above.
        // Otherwise a caller with a valid session and CSRF token could send
        // invalid ID tokens without limit, each one running the full
        // validation pipeline (JWKS fetch, signature, replay and revocation
        // lookups).
        OidcSessionHelper::recordRefresh(time());

        $result = $handler->handle($idToken, $sessionIssuer, $sessionAudience, $sessionSubject, $username, $sessionUserId);

        if ($result->success && $result->validatedToken !== null) {
            // Store the validator's revocation key: the literal jti when
            // present, or the synthetic per-issuance identifier when the IdP
            // omits jti. It is never null, and it matches what
            // jwt_grant_history and oidc_token_revocation index by, so logout
            // and revocation work for jti-less tokens too.
            OidcSessionHelper::updateTokenExpiry(
                $result->validatedToken->expiresAt,
                $result->validatedToken->revocationKey,
            );
        }

        return new JsonResponse($result->body, $result->httpStatus);
    }

    private function buildHandler(): OidcSessionRefreshHandler
    {
        $cache = ServiceContainer::getCache();
        $clock = new SystemClock(new \DateTimeZone('UTC'));

        // Strict SSRF policy in production; relaxed in dev so the docker
        // oidc-mock service (plain HTTP on the docker bridge) keeps working.
        $strictUrlPolicy = !$this->globals->getKernel()->isDev();
        $urlValidator = new OidcUrlValidator(
            requireHttps: $strictUrlPolicy,
            blockPrivateIps: $strictUrlPolicy,
            // Allow the same cross-host jwks_uri the login path allows (for
            // example Firebase's www.googleapis.com), so refresh re-validates
            // the token the same way sign-in did.
            allowedJwksHosts: OidcUrlValidator::parseHostList($this->globals->getString('oidc_jwks_allowed_hosts')),
        );

        // SsrfSafeHttpClient resolves DNS once through the validator and pins
        // the connection to the validated IPs (CURLOPT_RESOLVE), closing the
        // rebinding window between the check and the connect. It also
        // disables redirects so a 3xx cannot reopen that window.
        $httpClient = new SsrfSafeHttpClient(
            new Client(['timeout' => 10]),
            $urlValidator,
        );

        return new OidcSessionRefreshHandler(
            new OidcTokenValidator(
                $httpClient,
                new MinimalClaimMapper(),
                $clock,
                new JWTRepository(),
                new TokenRevocationService(),
                $cache,
                urlValidator: $urlValidator,
            ),
            new OidcDiscoveryClient($httpClient, $cache, urlValidator: $urlValidator),
            new DatabaseOidcRefreshAuditLogger(),
            new LocalOidcAccountPolicy(new ExternalIdentityRepository()),
            $this->globals->getInt('oidc_clock_skew_seconds'),
            $this->globals->getKernel()->getEventDispatcher(),
        );
    }

    private static function error(int $status, string $error): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status);
    }
}
