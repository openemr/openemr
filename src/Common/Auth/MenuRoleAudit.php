<?php

/**
 * Sentence recorded when an administrator changes a user's menu role.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

final class MenuRoleAudit
{
    /**
     * users.main_menu_role and users.patient_menu_role are varchar(50).
     * A longer posted name is stored as its first 50 characters.
     */
    public const COLUMN_LENGTH = 50;

    public static function stored(string $role): string
    {
        if (mb_strlen($role) <= self::COLUMN_LENGTH) {
            return $role;
        }

        return mb_substr($role, 0, self::COLUMN_LENGTH);
    }

    /**
     * Null when the role did not change, so the caller writes no row.
     */
    public static function comment(string $label, string $username, string $from, string $to): ?string
    {
        $from = self::stored($from);
        $to = self::stored($to);
        if ($from === $to) {
            return null;
        }

        return $label . ' for ' . $username
            . ' changed from "' . self::shown($from) . '" to "' . self::shown($to) . '"';
    }

    /**
     * A quote inside a role stays inside its own pair, so two roles that
     * both contain the word "to" cannot form the same sentence.
     */
    private static function shown(string $role): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $role);
    }
}
