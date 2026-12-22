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
     * @return array{portalUser: bool, active: bool, showForcePasswordChange: bool, forcePasswordChange: bool, passwordVersion: string}
     */
    public static function forUser(int $userId, ?int $editorUserId): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `portal_user`, `active`, `username` FROM `users` WHERE `id` = ?',
            [$userId]
        );
        if (!is_array($row)) {
            return ['portalUser' => false, 'active' => false, 'showForcePasswordChange' => false, 'forcePasswordChange' => false, 'passwordVersion' => ''];
        }
        $username = $row['username'] ?? null;
        $showForcePasswordChange = is_string($username) && self::eligible($userId, $username, $editorUserId);
        return [
            'portalUser' => ForcedPasswordChange::isSet($row['portal_user'] ?? null),
            'active' => ForcedPasswordChange::isSet($row['active'] ?? null),
            'showForcePasswordChange' => $showForcePasswordChange,
            'forcePasswordChange' => $showForcePasswordChange && ForcedPasswordChange::isRequired($userId),
            'passwordVersion' => $showForcePasswordChange ? ForcedPasswordChange::passwordVersion($userId) : '',
        ];
    }

    /**
     * Whether an administrator may require this user to choose a new password. The Edit User save checks
     * this again, so a stale or altered form can't set the requirement where the checkbox is hidden.
     */
    public static function canRequireNewPassword(int $userId, ?int $editorUserId): bool
    {
        $username = QueryUtils::fetchSingleValue('SELECT `username` FROM `users` WHERE `id` = ?', 'username', [$userId]);
        return is_string($username) && self::eligible($userId, $username, $editorUserId);
    }

    private static function eligible(int $userId, string $username, ?int $editorUserId): bool
    {
        // LDAP users keep their password in the directory, so an administrator cannot require a new one here.
        // An administrator editing their own account doesn't get the checkbox either: a reset there is their
        // own password change, which meets the requirement as it is saved.
        return $userId !== $editorUserId && !AuthUtils::useActiveDirectory($username);
    }
}
