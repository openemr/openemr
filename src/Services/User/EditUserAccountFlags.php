<?php

/**
 * The values behind the Portal, Active and Force Password Change checkboxes
 * on the Edit User form (templates/super/user/account_flags.html.twig).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\User;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\ForcedPasswordChange;
use OpenEMR\Common\Database\QueryUtils;

final class EditUserAccountFlags
{
    /**
     * @return array{portalUser: bool, active: bool, showForcePasswordChange: bool, forcePasswordChange: bool}
     */
    public static function forUser(int $userId, int $editorUserId): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `portal_user`, `active`, `username` FROM `users` WHERE `id` = ?',
            [$userId]
        );
        if (!is_array($row)) {
            return ['portalUser' => false, 'active' => false, 'showForcePasswordChange' => false, 'forcePasswordChange' => false];
        }
        $username = $row['username'] ?? null;
        // LDAP users keep their password in the directory, so an administrator cannot require a new one here.
        // An administrator editing their own account doesn't get the checkbox either: a reset there is their
        // own password change, which meets the requirement as it is saved.
        $showForcePasswordChange = $userId !== $editorUserId
            && is_string($username) && !AuthUtils::useActiveDirectory($username);
        return [
            'portalUser' => self::isSet($row['portal_user'] ?? null),
            'active' => self::isSet($row['active'] ?? null),
            'showForcePasswordChange' => $showForcePasswordChange,
            'forcePasswordChange' => $showForcePasswordChange && ForcedPasswordChange::isRequired($userId),
        ];
    }

    private static function isSet(mixed $value): bool
    {
        return is_numeric($value) && (int) $value !== 0;
    }
}
