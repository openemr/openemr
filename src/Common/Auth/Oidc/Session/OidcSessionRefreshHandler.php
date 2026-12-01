<?php

/**
 * Business-logic handler for OIDC session refresh.
 *
 * Accepts the pre-extracted request data (ID token, session-stored issuer /
 * audience / subject, current username) and runs the validation pipeline:
 * discovery → token validation → issuer pinning → subject pinning → account
 * checks → provider re-validation event → audit.
 *
 * Returns an {@see OidcSessionRefreshResult} that the HTTP endpoint
 * translates into a JSON response. The handler knows nothing about HTTP,
 * sessions, or CSRF — those are the endpoint's responsibility.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

readonly class OidcSessionRefreshHandler
{
    public function __construct(
        private OidcTokenValidator $tokenValidator,
        private OidcDiscoveryClient $discoveryClient,
        private OidcRefreshAuditLoggerInterface $auditLogger,
        private OidcAccountPolicyInterface $accountPolicy,
        private int $clockSkewSeconds = 30,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    /**
     * @param non-empty-string $idToken         The fresh ID token from the client.
     * @param non-empty-string $sessionIssuer   The issuer stored in the session at login.
     * @param non-empty-string $sessionAudience The audience stored in the session at login.
     * @param string           $sessionSubject  The subject (external ID) stored in the session at login. Must be non-empty; an empty value is rejected by the runtime check below as defense-in-depth against a caller that forgets to pre-validate.
     * @param string           $username        The local OpenEMR username for audit logging.
     * @param int              $sessionUserId   The local user ID stored in the session at login.
     */
    public function handle(
        string $idToken,
        string $sessionIssuer,
        string $sessionAudience,
        string $sessionSubject,
        string $username,
        int $sessionUserId,
    ): OidcSessionRefreshResult {
        // Subject pins the session to an external identity. Refusing refresh
        // when it's missing prevents a session in an inconsistent state from
        // being kept alive by any token from the same issuer/audience.
        if ($sessionSubject === '') {
            $this->auditLogger->subjectMismatch($username);
            return OidcSessionRefreshResult::error(401, 'subject_missing');
        }

        // 1. Discover provider metadata
        try {
            $metadata = $this->discoveryClient->getMetadata($sessionIssuer);
        } catch (OidcDiscoveryException) {
            $this->auditLogger->discoveryFailed($username);
            return OidcSessionRefreshResult::error(401, 'token_invalid', 'Discovery failed');
        }

        // 2. Validate the token
        $parameters = new OidcValidationParameters(
            expectedIssuer: $sessionIssuer,
            expectedAudience: $sessionAudience,
            clockSkewSeconds: $this->clockSkewSeconds > 0 ? $this->clockSkewSeconds : 30,
        );

        try {
            $validatedToken = $this->tokenValidator->validate($idToken, $metadata->jwksUri, $parameters);
        } catch (OidcTokenValidationException) {
            $this->auditLogger->tokenValidationFailed($username);
            return OidcSessionRefreshResult::error(401, 'token_invalid', 'Token validation failed');
        }

        // 3. Issuer pinning — must match session
        if ($validatedToken->identity->issuer !== $sessionIssuer) {
            $this->auditLogger->issuerMismatch($username);
            return OidcSessionRefreshResult::error(401, 'issuer_mismatch');
        }

        // 4. Subject pinning — must match session
        if ($validatedToken->identity->externalId !== $sessionSubject) {
            $this->auditLogger->subjectMismatch($username);
            return OidcSessionRefreshResult::error(401, 'subject_mismatch');
        }

        // 5. Account checks. A valid token for the right person is not enough:
        // the account may have been disabled or unlinked since sign-in, and the
        // session must not outlive that.
        if ($sessionUserId <= 0) {
            $this->auditLogger->refreshRejected($username, 'no user ID in session');
            return OidcSessionRefreshResult::error(401, 'refresh_rejected');
        }
        $denyReason = $this->accountPolicy->denyReason(
            new ExternalIdentityMapping($sessionUserId, $sessionIssuer, $sessionSubject),
        );
        if ($denyReason !== null) {
            $this->auditLogger->refreshRejected($username, $denyReason);
            return OidcSessionRefreshResult::error(401, 'refresh_rejected');
        }

        // 6. Provider-specific checks, such as a tenant allowlist. A listener
        // that throws leaves the session unextended: the exception reaches the
        // endpoint before it records the new expiry.
        if ($this->eventDispatcher instanceof EventDispatcherInterface) {
            $event = new OidcRefreshValidationEvent($validatedToken, $username);
            $this->eventDispatcher->dispatch($event, OidcRefreshValidationEvent::EVENT_NAME);
            if ($event->isRejected()) {
                $reason = $event->getRejectionReason();
                $this->auditLogger->refreshRejected($username, $reason !== '' ? $reason : 'denied by provider policy');
                return OidcSessionRefreshResult::error(401, 'refresh_rejected');
            }
        }

        // 7. Success
        $this->auditLogger->refreshSucceeded($username);

        return OidcSessionRefreshResult::ok($validatedToken);
    }
}
