<?php

/**
 * Outcome of AuthUtils::checkExternalAccount(), with what a session needs
 * when the account may sign in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

final readonly class ExternalAccountStatus
{
    /**
     * @param ?non-empty-string $failure why the account may not sign in, worded to follow
     *   "user …" in an audit row, or null when it may
     */
    private function __construct(
        public ?string $failure,
        public string $username,
        public string $authGroup,
        public string $passwordHash,
    ) {
    }

    /**
     * @param non-empty-string $failure
     */
    public static function denied(string $failure, string $username = '', string $authGroup = ''): self
    {
        return new self($failure, $username, $authGroup, '');
    }

    public static function allowed(string $username, string $authGroup, string $passwordHash): self
    {
        return new self(null, $username, $authGroup, $passwordHash);
    }
}
