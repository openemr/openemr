<?php

/**
 * Reads and sets users_secure.force_new_password, the flag with which an
 * administrator requires a user to choose a new password at next sign-in.
 * AuthUtils::updatePassword() clears it when the user changes their own
 * password, and writes it with an administrator's reset when asked to.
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
    /** @param int|string $userId the users_secure id, as an int or as AuthUtils::getUserId() returns it */
    public static function isRequired(int|string $userId): bool
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `force_new_password` FROM `users_secure` WHERE `id` = ?',
            [$userId],
            log: false
        );
        return is_array($row) && self::isSet($row['force_new_password'] ?? null);
    }

    /**
     * Whether an OAuth sign-in must be refused until the user picks a new password.
     * A user whose password lives in a directory (LDAP) has no local password to
     * change, so a flag left from before the move doesn't lock them out.
     */
    public static function blocksOAuthSignIn(int|string $userId, ?string $username): bool
    {
        if ($username !== null && $username !== '' && AuthUtils::useActiveDirectory($username)) {
            return false;
        }
        return self::isRequired($userId);
    }

    /** Whether a tinyint(1) flag read from the database, such as force_new_password, is set. */
    public static function isSet(mixed $value): bool
    {
        return $value === 1 || $value === '1';
    }

    /**
     * The value an Edit User save should write, or null to write nothing.
     * The save writes only a change the administrator made, so an older form
     * saved for another edit leaves a newer setting alone. It always writes a
     * box ticked with a password reset, so the reset password carries the
     * requirement.
     *
     * @param string $shown the value the form loaded with, or '' when the form had no checkbox
     * @param string $posted the checkbox as submitted
     */
    public static function editUserChoice(string $shown, string $posted, bool $withReset): ?bool
    {
        if ($shown === '') {
            return null;
        }
        $required = $posted === '1';
        if (($withReset && $required) || $required !== ($shown === '1')) {
            return $required;
        }
        return null;
    }

    /**
     * Names the password an Edit User form was opened against: a SHA-256 digest of
     * the stored hash, which a new salt changes on every reset. The digest reveals
     * neither the hash nor its salt. '' when the user has no password row.
     */
    public static function passwordVersion(int $userId): string
    {
        $version = QueryUtils::fetchSingleValue(
            'SELECT SHA2(`password`, 256) AS `version` FROM `users_secure` WHERE `id` = ?',
            'version',
            [$userId]
        );
        return is_string($version) ? $version : '';
    }

    /**
     * Set the requirement for the password named by $passwordVersion. It returns
     * false, writing nothing, when the password has been set again since, so a
     * choice made against an older password doesn't carry over to a newer one.
     */
    public static function setRequiredFor(int $userId, bool $required, string $passwordVersion): bool
    {
        $sql = <<<'SQL'
            UPDATE `users_secure`
            SET `force_new_password` = ?
            WHERE `id` = ? AND SHA2(`password`, 256) = ?
            SQL;
        QueryUtils::sqlStatementThrowException($sql, [$required ? 1 : 0, $userId, $passwordVersion]);
        if (QueryUtils::affectedRows() === 1) {
            return true;
        }
        // MySQL counts only changed rows, so a row already holding the value reads 0 too.
        return self::passwordVersion($userId) === $passwordVersion && self::isRequired($userId) === $required;
    }
}
