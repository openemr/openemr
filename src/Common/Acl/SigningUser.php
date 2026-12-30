<?php

/**
 * The signed-in user as the e-sign rule sees them: the username (forms.user is a username) and the user id
 * (form_encounter.provider_id and supervisor_id are ids).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Acl;

final readonly class SigningUser
{
    public function __construct(public string $username, public int $id)
    {
    }

    /**
     * Build the user from the session values, which PHP does not type: anything that is not a username or a
     * whole-number id becomes an empty username or id 0, which never matches an encounter.
     */
    public static function fromSession(mixed $username, mixed $id): self
    {
        $userId = filter_var($id, FILTER_VALIDATE_INT);
        return new self(is_string($username) ? $username : '', $userId === false ? 0 : $userId);
    }
}
