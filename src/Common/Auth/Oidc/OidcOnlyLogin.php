<?php

/**
 * Refuses password and Google sign-in while OIDC-only login is in force.
 *
 * OIDC-only login (oidc_local_login_disabled) is in force only while OIDC
 * login is on (oidc_enabled) and an OIDC provider reports ready. Otherwise
 * refusing local sign-in would lock every user out, so sign-in fails open
 * and a warning is logged instead. The check runs on the server, so a
 * forged POST that skips the hidden login form is refused too.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthEvent;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerInterface;

final readonly class OidcOnlyLogin
{
    public const LOCAL_LOGIN_DISABLED = 'oidc_local_login_disabled';
    public const OIDC_ENABLED = 'oidc_enabled';

    /** Caps the attacker-supplied user name in the fail-open warning. */
    private const LOGGED_USER_MAX_LENGTH = 64;

    private OidcProviderReadiness $readiness;

    private LoggerInterface $logger;

    private EventAuditLogger $auditLogger;

    /**
     * Collaborators left null default to the kernel's dispatcher, the
     * system logger and the audit logger.
     */
    public function __construct(
        private OEGlobalsBag $globals,
        ?OidcProviderReadiness $readiness = null,
        ?LoggerInterface $logger = null,
        ?EventAuditLogger $auditLogger = null,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->readiness = $readiness ?? new OidcProviderReadiness($globals->getKernel()->getEventDispatcher(), $this->logger);
        $this->auditLogger = $auditLogger ?? EventAuditLogger::getInstance();
    }

    /**
     * Whether a sign-in with this first factor may go ahead. Writes an
     * audit row for every refusal.
     */
    public function admits(FirstFactor $firstFactor, ?string $attemptedUser): bool
    {
        if ($firstFactor === FirstFactor::Oidc || !$this->globals->getBoolean(self::LOCAL_LOGIN_DISABLED)) {
            return true;
        }
        if ($this->globals->getBoolean(self::OIDC_ENABLED) && $this->readiness->resolve()->isReady()) {
            $this->auditLogger->logAuthFailure(AuthEvent::login(), $attemptedUser, '', 'local sign-in refused, OIDC-only login is on');
            return false;
        }

        $loggedUser = $attemptedUser ?? '';
        if (mb_strlen($loggedUser) > self::LOGGED_USER_MAX_LENGTH) {
            $loggedUser = mb_substr($loggedUser, 0, self::LOGGED_USER_MAX_LENGTH) . '…';
        }
        $this->logger->warning('OIDC-only login is on but not in force, because OIDC login is off or no OIDC provider is ready; allowing local sign-in', [
            'authUser' => $loggedUser,
            'firstFactor' => $firstFactor->value,
        ]);
        return true;
    }
}
