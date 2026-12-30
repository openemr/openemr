<?php

/**
 * The active OpenEMR user a verified Google ID token belongs to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

final readonly class GoogleIdentity
{
    /**
     * @param array<mixed> $user the users row the login copies into the session
     * @param ?string $hostedDomain the token's hd claim, the account's Google
     *        Workspace domain, or null when it has none
     */
    public function __construct(
        public int $userId,
        public string $username,
        public array $user,
        public string $authGroup,
        public string $hash,
        public string $email,
        public ?string $hostedDomain,
    ) {
    }
}
