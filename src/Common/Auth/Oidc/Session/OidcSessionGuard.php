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
use OpenEMR\Common\Auth\Oidc\Event\OidcLogoutEvent;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class OidcSessionGuard
{
    private EventDispatcherInterface $dispatcher;

    private TokenRevocationCheckerInterface $revocations;

    private ClockInterface $clock;

    /**
     * Collaborators left null come from the kernel and the service container.
     */
    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?TokenRevocationCheckerInterface $revocations = null,
        ?ClockInterface $clock = null,
    ) {
        $this->dispatcher = $dispatcher ?? OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $this->revocations = $revocations ?? new TokenRevocationService(EventAuditLogger::getInstance());
        $this->clock = $clock ?? ServiceContainer::getClock();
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
            return 'OIDC token revoked, so force logout';
        }
        $expiry = $helper->getTokenExpiry();
        if ($expiry === null || $expiry <= $this->clock->now()->getTimestamp()) {
            return 'OIDC token expired, so force logout';
        }
        return null;
    }

    /**
     * Forget the token an earlier OIDC sign-in left in the session, as a new
     * login must.
     */
    public function forgetToken(SessionInterface $session): void
    {
        (new OidcSessionHelper($session))->clearTokenMetadata();
    }

    /**
     * Dispatch OidcLogoutEvent for a session an OIDC sign-in started, and
     * forget its token. Does nothing for any other session.
     */
    public function signOut(SessionInterface $session): void
    {
        $helper = new OidcSessionHelper($session);
        if (!$helper->isOidcSession()) {
            return;
        }
        $issuer = $helper->getIssuer();
        $subject = $helper->getSubject();
        if ($issuer !== null && $subject !== null) {
            $username = $session->get('authUser');
            $this->dispatcher->dispatch(
                new OidcLogoutEvent($issuer, $subject, is_string($username) ? $username : '', $helper->getRevocationKey()),
                OidcLogoutEvent::EVENT_NAME,
            );
        }
        $helper->clearTokenMetadata();
    }
}
