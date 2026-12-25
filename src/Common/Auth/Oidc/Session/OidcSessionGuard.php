<?php

/**
 * Ends a session that an OIDC sign-in started when its token lapses, and
 * tells modules when the user signs out of one.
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

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\Oidc\Event\OidcLogoutEvent;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\FailOpenEventDispatch;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class OidcSessionGuard
{
    private EventDispatcherInterface $dispatcher;

    private TokenRevocationCheckerInterface $revocations;

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * Collaborators left null come from the kernel and the service container.
     */
    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?TokenRevocationCheckerInterface $revocations = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->dispatcher = $dispatcher ?? OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $this->revocations = $revocations ?? new TokenRevocationService(EventAuditLogger::getInstance());
        $this->clock = $clock ?? ServiceContainer::getClock();
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    /**
     * Why the session must end now, as an audit comment: the token it rests
     * on was revoked, or expired without a refresh. Null when the session
     * may go on, or did not start with an OIDC sign-in.
     *
     * @return ?non-empty-string
     */
    public function endReason(SessionInterface $session): ?string
    {
        $helper = new OidcSessionHelper($session);
        if (!$helper->isOidcSession()) {
            return null;
        }
        if ($helper->isTokenRevoked($this->revocations)) {
            return 'OIDC token revoked';
        }
        $expiry = $helper->getTokenExpiry();
        if ($expiry === null || $expiry <= $this->clock->now()->getTimestamp()) {
            return 'OIDC token expired';
        }
        return null;
    }

    /**
     * Drop the token an earlier OIDC sign-in left, once a login by another
     * first factor replaced its user. Call it only after that login
     * succeeds: a failed one leaves the earlier user signed in, and the
     * session must then keep the token that can end it.
     */
    public function loginSucceeded(SessionInterface $session, FirstFactor $firstFactor): void
    {
        if ($firstFactor !== FirstFactor::Oidc) {
            (new OidcSessionHelper($session))->clearTokenMetadata();
        }
    }

    /**
     * Tell modules that the user signed out of a session an OIDC sign-in
     * started, then close the session. A listener's failure never keeps the
     * session open.
     *
     * @param \Closure(): void $closeSession
     */
    public function signOut(SessionInterface $session, \Closure $closeSession): void
    {
        try {
            $this->dispatchLogout($session);
        } finally {
            $closeSession();
        }
    }

    private function dispatchLogout(SessionInterface $session): void
    {
        $helper = new OidcSessionHelper($session);
        $issuer = $helper->getIssuer();
        $subject = $helper->getSubject();
        if (!$helper->isOidcSession() || $issuer === null || $subject === null) {
            return;
        }
        $username = $session->get('authUser');
        FailOpenEventDispatch::dispatch(
            $this->dispatcher,
            $this->logger,
            new OidcLogoutEvent($issuer, $subject, is_string($username) ? $username : '', $helper->getRevocationKey()),
            OidcLogoutEvent::EVENT_NAME,
        );
    }
}
