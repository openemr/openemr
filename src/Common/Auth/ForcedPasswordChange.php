<?php

/**
 * Reads and sets users_secure.force_new_password, the flag with which an
 * administrator requires a user to choose a new password at next sign-in.
 * AuthUtils::updatePassword() clears it on every successful change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Database\QueryUtils;

final class ForcedPasswordChange
{
    public static function isRequired(int $userId): bool
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `force_new_password` FROM `users_secure` WHERE `id` = ?',
            [$userId],
            log: false
        );
        return is_array($row) && self::isSet($row['force_new_password'] ?? null);
    }

    /** Whether a force_new_password value read from the database is set. */
    public static function isSet(mixed $value): bool
    {
        return is_numeric($value) && (int) $value !== 0;
    }

    /**
     * Save the Edit User checkbox. $shown is the value the form loaded with
     * ('' when the form had no checkbox) and $posted the checkbox as
     * submitted. Only a change the administrator made is written, so saving
     * an older form for another edit leaves a newer setting alone. A ticked
     * box saved with a password reset is always written, because the reset
     * password must carry the requirement even if the user met an earlier
     * one after the form loaded.
     *
     * @return ?bool the value written, or null when nothing was written
     */
    public static function saveFromEditUser(int $userId, string $shown, string $posted, bool $withReset): ?bool
    {
        if ($shown === '') {
            return null;
        }
        $required = $posted === '1';
        if (($withReset && $required) || $required !== ($shown === '1')) {
            self::setRequired($userId, $required);
            return $required;
        }
        return null;
    }

    /**
     * Undo a saveFromEditUser() write after the password reset saved with it
     * was refused. The value goes back only while it is still the one this
     * save wrote, so a newer setting from another save is kept.
     */
    public static function undoAfterRefusedReset(int $userId, ?bool $written, bool $before): void
    {
        if ($written === null || $written === $before) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users_secure` SET `force_new_password` = ? WHERE `id` = ? AND `force_new_password` = ?',
            [$before ? 1 : 0, $userId, $written ? 1 : 0]
        );
    }

    public static function setRequired(int $userId, bool $required): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users_secure` SET `force_new_password` = ? WHERE `id` = ?',
            [$required ? 1 : 0, $userId]
        );
    }
}
