<?php

/**
 * Dispatched after the provider-agnostic OIDC session-refresh validation
 * (discovery, signature, issuer/audience/subject pinning) and core's account
 * checks (OidcAccountPolicyInterface) have passed, giving
 * provider-specific modules a chance to apply additional checks against the
 * freshly validated token — for example re-evaluating a GCIP tenant allowlist
 * so that revoking a tenant ends live sessions instead of waiting for each
 * token to expire.
 *
 * A listener that wants to deny the refresh calls {@see self::reject()}; the
 * refresh handler then fails the refresh (forcing re-login) instead of
 * extending the session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Event;

use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use Symfony\Contracts\EventDispatcher\Event;

final class OidcRefreshValidationEvent extends Event
{
    public const EVENT_NAME = 'oidc.refresh.validate';

    private bool $rejected = false;

    private string $rejectionReason = '';

    public function __construct(
        public readonly ValidatedToken $token,
        public readonly string $username,
    ) {
    }

    /**
     * Deny the refresh. The session is not extended and the user must re-login.
     */
    public function reject(string $reason): void
    {
        $this->rejected = true;
        $this->rejectionReason = $reason;
    }

    public function isRejected(): bool
    {
        return $this->rejected;
    }

    public function getRejectionReason(): string
    {
        return $this->rejectionReason;
    }
}
