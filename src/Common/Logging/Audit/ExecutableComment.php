<?php

/**
 * Decides whether a server runs the SQL inside an executable comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

/**
 * Executable comments are written as `/*! ... *\/` or, for MariaDB only,
 * `/*M! ... *\/`, optionally followed by a version number.
 */
final class ExecutableComment
{
    /**
     * MariaDB ignores MySQL-style version guards from 5.7.0 through 9.99.99,
     * because those versions belong to MySQL 5.7 and later.
     */
    private const int MARIADB_IGNORED_MIN = 50700;

    private const int MARIADB_IGNORED_MAX = 99999;

    /**
     * @param 'mariadb'|'mysql' $flavor
     * @param int $serverVersion server version as major * 10000 + minor * 100 + patch
     * @param int $offset byte offset of the opening slash of the comment in $sql
     */
    public static function runsOn(string $flavor, int $serverVersion, string $sql, int $offset): bool
    {
        $mariaComment = substr($sql, $offset + 2, 2) === 'M!';
        if ($mariaComment && $flavor !== 'mariadb') {
            return false;
        }
        $digitAt = $offset + ($mariaComment ? 4 : 3);
        $digits = '';
        while (isset($sql[$digitAt]) && ctype_digit($sql[$digitAt])) {
            $digits .= $sql[$digitAt];
            $digitAt++;
        }
        if ($digits === '') {
            return true;
        }
        $guard = (int) $digits;
        if (
            !$mariaComment
            && $flavor === 'mariadb'
            && $guard >= self::MARIADB_IGNORED_MIN
            && $guard <= self::MARIADB_IGNORED_MAX
        ) {
            return false;
        }

        return $serverVersion >= $guard;
    }
}
