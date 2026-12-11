<?php

/**
 * Turns OIDC-only login off after a globals save that leaves it unable to
 * take effect.
 *
 * Sign-in already fails open while OIDC-only login can't be in force, so a
 * setting left on would look active while passwords still work. The save
 * turns it off and says so, but only for a definite NotReady, or for Ready
 * with OIDC login off. NoProvider (the provider module is disabled) and
 * ProbeFailed leave it alone, so it takes effect again once the provider
 * is back.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class OidcOnlyLoginReconciler
{
    private OidcProviderReadiness $readiness;

    private EventAuditLogger $auditLogger;

    /**
     * Collaborators left null default to the kernel's dispatcher, the
     * system logger and the audit logger.
     */
    public function __construct(
        ?OidcProviderReadiness $readiness = null,
        ?EventAuditLogger $auditLogger = null,
    ) {
        $this->readiness = $readiness ?? new OidcProviderReadiness(
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
            ServiceContainer::getLogger(),
        );
        $this->auditLogger = $auditLogger ?? EventAuditLogger::getInstance();
    }

    /**
     * Reads the saved globals, so call it after the save commits. Returns
     * whether it turned OIDC-only login off; the audit row names the admin
     * signed in to $session.
     */
    public function reconcile(SessionInterface $session): bool
    {
        if (!$this->savedFlag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED)) {
            return false;
        }
        if (!self::forcesOff($this->readiness->resolve(), $this->savedFlag(OidcOnlyLogin::OIDC_ENABLED))) {
            return false;
        }

        QueryUtils::sqlStatementThrowException(
            'UPDATE `globals` SET `gl_value` = ? WHERE `gl_name` = ? AND `gl_index` = 0',
            ['0', OidcOnlyLogin::LOCAL_LOGIN_DISABLED],
        );
        $actorUser = $session->get('authUser');
        $actorGroup = $session->get('authProvider');
        $this->auditLogger->newEvent(
            'security-administration-update',
            is_string($actorUser) ? $actorUser : '',
            is_string($actorGroup) ? $actorGroup : '',
            1,
            'OIDC-only login turned off by the system: OIDC login is off or no OIDC provider is ready',
        );
        return true;
    }

    public static function forcesOff(OidcReadiness $readiness, bool $oidcEnabled): bool
    {
        return match ($readiness) {
            OidcReadiness::NotReady => true,
            OidcReadiness::Ready => !$oidcEnabled,
            OidcReadiness::NoProvider, OidcReadiness::ProbeFailed => false,
        };
    }

    private function savedFlag(string $name): bool
    {
        return QueryUtils::fetchSingleValue(
            'SELECT `gl_value` FROM `globals` WHERE `gl_name` = ? AND `gl_index` = 0',
            'gl_value',
            [$name],
        ) === '1';
    }
}
