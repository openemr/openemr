<?php

/**
 * The user an MFA challenge is for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class MfaChallengeUser
{
    private function __construct(
        public int|string $id,
        public string $username,
        public string $authGroup,
    ) {
    }

    /**
     * The user of the login held for its second factor, when the request
     * answers the challenge. Otherwise the user the first factor signed in to
     * the session in this request, or null when there is none.
     */
    public static function of(?PendingMfaLogin $pending, SessionInterface $session): ?self
    {
        if ($pending instanceof PendingMfaLogin) {
            return new self($pending->userId, $pending->username, $pending->authGroup);
        }
        $id = $session->get('authUserID');
        $username = $session->get('authUser');
        $authGroup = $session->get('authProvider');
        if (
            !(is_int($id) || (is_string($id) && $id !== ''))
            || !is_string($username)
            || !is_string($authGroup)
        ) {
            return null;
        }
        return new self($id, $username, $authGroup);
    }
}
