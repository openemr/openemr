<?php

/**
 * Extends an OIDC session when the browser presents a fresh ID token for the
 * identity the session signed in as.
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

use OpenEMR\Common\Auth\Oidc\Audit\OidcRefreshAuditLoggerInterface;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryException;
use OpenEMR\Common\Auth\Oidc\Event\OidcRefreshValidationEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidationException;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\OidcValidationParameters;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Utils\ValidationUtils;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class OidcSessionRefreshHandler
{
    /**
     * @param non-negative-int $clockSkewSeconds leeway for the token's exp, nbf and iat
     */
    public function __construct(
        private OidcTokenValidator $tokenValidator,
        private OidcDiscoveryClient $discoveryClient,
        private TokenRevocationCheckerInterface $revocationChecker,
        private OidcAccountPolicyInterface $accountPolicy,
        private OidcRefreshAuditLoggerInterface $auditLogger,
        private EventDispatcherInterface $eventDispatcher,
        private ClockInterface $clock,
        private int $clockSkewSeconds = OidcValidationParameters::DEFAULT_CLOCK_SKEW_SECONDS,
    ) {
    }

    /**
     * On success, the session rests on the new token: its expiry and revocation key.
     *
     * @param ?string $csrfToken the posted csrf_token_form value
     * @param ?string $idToken the posted oidc_id_token value
     */
    public function handle(SessionInterface $session, ?string $csrfToken, ?string $idToken): OidcSessionRefreshResult
    {
        $oidcSession = new OidcSessionHelper($session);
        if (!$oidcSession->isOidcSession()) {
            return OidcSessionRefreshResult::error(400, 'not_oidc_session');
        }

        $now = $this->clock->now()->getTimestamp();
        if ($oidcSession->isRefreshOnCooldown($now)) {
            return OidcSessionRefreshResult::error(429, 'too_many_requests');
        }

        $username = $session->get('authUser');
        $username = is_string($username) ? $username : '';

        // A revoked session must not trade up to a fresh token, whose new
        // revocation key the revocation would no longer match.
        if ($oidcSession->isTokenRevoked($this->revocationChecker)) {
            $this->auditLogger->refreshRejected($username, 'session token revoked');
            return OidcSessionRefreshResult::error(401, 'token_revoked');
        }

        if (!self::csrfTokenMatches($session, $csrfToken)) {
            $this->auditLogger->csrfFailed($username);
            return OidcSessionRefreshResult::error(403, 'csrf_failed');
        }

        if ($idToken === null || $idToken === '') {
            $this->auditLogger->refreshRejected($username, 'no token posted');
            return OidcSessionRefreshResult::error(400, 'missing_token');
        }

        $issuer = $oidcSession->getIssuer();
        $audience = $oidcSession->getAudience();
        $subject = $oidcSession->getSubject();
        if ($issuer === null || $audience === null || $subject === null) {
            $this->auditLogger->refreshRejected($username, 'session lacks issuer, audience or subject');
            return OidcSessionRefreshResult::error(400, 'not_oidc_session');
        }

        // Count failed attempts toward the cooldown too: each one fetches
        // keys and checks the signature, replay and revocation.
        $oidcSession->recordRefresh($now);

        try {
            $metadata = $this->discoveryClient->getMetadata($issuer);
        } catch (OidcDiscoveryException) {
            $this->auditLogger->discoveryFailed($username);
            return OidcSessionRefreshResult::error(401, 'token_invalid');
        }

        $parameters = new OidcValidationParameters($issuer, $audience, $this->clockSkewSeconds);
        try {
            $token = $this->tokenValidator->validate($idToken, $metadata->jwksUri, $parameters);
        } catch (OidcTokenValidationException) {
            $this->auditLogger->tokenValidationFailed($username);
            return OidcSessionRefreshResult::error(401, 'token_invalid');
        }

        // The validator pinned the issuer; the subject pins the person.
        if ($token->identity->externalId !== $subject) {
            $this->auditLogger->identityMismatch($username);
            return OidcSessionRefreshResult::error(401, 'subject_mismatch');
        }

        // A valid token for the right person is not enough: an administrator
        // may have disabled or unlinked the account since sign-in.
        $userId = ValidationUtils::parsePositiveInt($session->get('authUserID'));
        if ($userId === null) {
            $this->auditLogger->refreshRejected($username, 'no user id in session');
            return OidcSessionRefreshResult::error(401, 'refresh_rejected');
        }
        $denyReason = $this->accountPolicy->denyReason(
            new ExternalIdentityMapping($userId, $issuer, $subject),
        );
        if ($denyReason !== null) {
            $this->auditLogger->refreshRejected($username, $denyReason);
            return OidcSessionRefreshResult::error(401, 'refresh_rejected');
        }

        // Provider modules add their own checks, such as a tenant allowlist.
        $event = new OidcRefreshValidationEvent($token, $username);
        $this->eventDispatcher->dispatch($event, OidcRefreshValidationEvent::EVENT_NAME);
        $rejection = $event->getRejectionReason();
        if ($rejection !== null) {
            $this->auditLogger->refreshRejected($username, $rejection);
            return OidcSessionRefreshResult::error(401, 'refresh_rejected');
        }

        // The checks above can take seconds. Look again, or a revocation
        // recorded meanwhile would be lost with the old revocation key.
        if ($oidcSession->isTokenRevoked($this->revocationChecker)) {
            $this->auditLogger->refreshRejected($username, 'session token revoked');
            return OidcSessionRefreshResult::error(401, 'token_revoked');
        }

        // Audit first: if the audit write fails, the session stays as it was
        // rather than extending with no record of the refresh.
        $this->auditLogger->refreshSucceeded($username);
        $oidcSession->updateTokenExpiry($token);

        return OidcSessionRefreshResult::ok($token->expiresAt);
    }

    private static function csrfTokenMatches(SessionInterface $session, ?string $csrfToken): bool
    {
        // A session that never rendered a page has no CSRF key, and the check throws.
        try {
            return CsrfUtils::verifyCsrfToken($csrfToken ?? '', $session);
        } catch (\RuntimeException) {
            return false;
        }
    }
}
