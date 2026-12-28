<?php

/**
 * Decides whether the account behind an OIDC session may keep it.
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

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;

interface OidcAccountPolicyInterface
{
    /**
     * @param ExternalIdentityMapping $identity the session's user id, issuer and subject
     * @return ?non-empty-string why the session may not continue, for the audit log, or null when it may
     */
    public function denyReason(ExternalIdentityMapping $identity): ?string;
}
