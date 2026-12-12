<?php

/**
 * Picks the upgrade file a browser-started database upgrade begins from.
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
     * recorded version. Starting there re-runs the file that produced a
     * development build's schema and never skips a file the database lacks.
     *
     * @param list<string> $available start versions of the upgrade files, such as "8.6.0" for 8_6_0-to-8_7_0_upgrade.sql
     * @param string $installed the database's recorded version, such as "8.6.0"
     */
    public static function select(array $available, string $installed): ?string
    {
        $selected = null;
        foreach ($available as $version) {
            if (version_compare($version, $installed, '>')) {
                continue;
            }
            if ($selected === null || version_compare($version, $selected, '>')) {
                $selected = $version;
            }
        }

        return $selected;
    }
}
