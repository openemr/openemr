<?php

/**
 * Lists the statements the site database is running, so the upgrade page can
 * show that a long step is still working.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;

final class SiteDatabaseActivity
{
    /**
     * Summaries of what every other session is running on this connection's
     * database. The lookup skips audit logging, since each logged poll would
     * show up in the next one.
     *
     * @return list<string>
     */
    public static function runningStatements(): array
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            <<<'SQL'
            SELECT INFO FROM INFORMATION_SCHEMA.PROCESSLIST
            WHERE
                COMMAND <> 'Sleep'
                AND INFO NOT LIKE '%INFORMATION_SCHEMA.PROCESSLIST%'
                AND DB = DATABASE()
            SQL,
        );
        $statements = [];
        foreach ($rows as $row) {
            $info = $row['INFO'] ?? null;
            if (is_string($info)) {
                $statements[] = self::summarize($info);
            }
        }
        return $statements;
    }

    /**
     * Keeps only a statement's uppercase words, so no quoted name or value
     * reaches the page.
     */
    public static function summarize(string $statement): string
    {
        return Preg::replace(
            ['!`.*?`!', "!'.*?'!", '!".*?"!', '![^A-Z]+!'],
            ['', '', '', ' * '],
            mb_scrub($statement, 'UTF-8'),
        );
    }
}
