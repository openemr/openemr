<?php

/**
 * Records the outcome of each OIDC session refresh.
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

interface OidcRefreshAuditLoggerInterface
{
    public function csrfFailed(string $username): void;

    public function discoveryFailed(string $username): void;

    public function tokenValidationFailed(string $username): void;

    public function identityMismatch(string $username): void;

    /**
     * @param non-empty-string $reason why the account checks or a module refused
     */
    public function refreshRejected(string $username, string $reason): void;

    public function refreshSucceeded(string $username): void;
}
