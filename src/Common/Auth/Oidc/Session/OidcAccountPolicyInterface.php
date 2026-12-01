<?php

/**
 * Decides whether an OIDC session may be extended, given the local user it
 * belongs to and the external identity it was started with.
 *
 * The session-refresh handler asks this after it has validated the fresh ID
 * token and pinned its issuer and subject to the session's. The default,
 * LocalOidcAccountPolicy, applies the same account checks as sign-in; a
 * deployment can bind another implementation, such as one that asks an
 * external policy decision point.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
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
     * @param ExternalIdentityMapping $identity The session's user ID, issuer and subject.
     * @return ?non-empty-string Why the session may not continue, for the audit log, or null when it may.
     */
    public function denyReason(ExternalIdentityMapping $identity): ?string;
}
