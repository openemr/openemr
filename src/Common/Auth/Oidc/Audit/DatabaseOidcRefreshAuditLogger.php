<?php

/**
 * Writes OIDC session refresh outcomes to the audit log as login events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Audit;

use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class DatabaseOidcRefreshAuditLogger implements OidcRefreshAuditLoggerInterface
{
    public function __construct(
        private EventAuditLogger $auditLogger,
    ) {
    }

    public function csrfFailed(string $username): void
    {
        $this->record($username, false, 'OIDC refresh failed: CSRF verification');
    }

    public function discoveryFailed(string $username): void
    {
        $this->record($username, false, 'OIDC refresh failed: discovery error');
    }

    public function tokenValidationFailed(string $username): void
    {
        $this->record($username, false, 'OIDC refresh failed: token validation');
    }

    public function identityMismatch(string $username): void
    {
        $this->record($username, false, 'OIDC refresh failed: token is for another identity');
    }

    public function refreshRejected(string $username, string $reason): void
    {
        $this->record($username, false, 'OIDC refresh denied: ' . $reason);
    }

    public function refreshSucceeded(string $username): void
    {
        $this->record($username, true, 'OIDC session refreshed');
    }

    private function record(string $username, bool $success, string $comment): void
    {
        $this->auditLogger->newEvent('login', $username, '', $success ? 1 : 0, $comment);
    }
}
