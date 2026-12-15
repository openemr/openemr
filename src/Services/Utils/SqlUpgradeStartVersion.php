<?php

/**
 * Picks the upgrade files a browser-started database upgrade may begin from.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

final class SqlUpgradeStartVersion
{
    /**
     * The newest upgrade file that starts at or below the database's
     * recorded version, then the file before it, newest first.
     *
     * A release database starts at the first. A development database
     * records the version it was heading toward, so its missing changes
     * may sit in the file before. Neither choice skips a file the
     * database lacks.
     *
     * @param list<string> $available start versions of the upgrade files, such as "8.6.0" for 8_6_0-to-8_7_0_upgrade.sql
     * @param string $installed the database's recorded version, such as "8.6.0"
     * @return list<string> at most two start versions
     */
    public static function choices(array $available, string $installed): array
    {
        $eligible = array_values(array_filter(
            $available,
            static fn(string $version): bool => version_compare($version, $installed, '<='),
        ));
        usort($eligible, static fn(string $a, string $b): int => version_compare($b, $a));

        return array_slice($eligible, 0, 2);
    }
}
