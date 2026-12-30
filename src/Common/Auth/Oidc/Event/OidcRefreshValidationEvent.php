<?php

/**
 * Lets a module refuse to extend an OIDC session, after core has validated the fresh token.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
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

    /** @var ?non-empty-string */
    private ?string $rejectionReason = null;

    public function __construct(
        public readonly ValidatedToken $token,
        public readonly string $username,
    ) {
    }

    /**
     * Core then leaves the session to expire, and the user signs in again.
     *
     * @param non-empty-string $reason for the audit log
     */
    public function reject(string $reason): void
    {
        $this->rejectionReason = $reason;
        $this->stopPropagation();
    }

    /**
     * @return ?non-empty-string null unless a listener rejected the refresh
     */
    public function getRejectionReason(): ?string
    {
        return $this->rejectionReason;
    }
}
