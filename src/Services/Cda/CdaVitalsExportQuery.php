<?php

/**
 * Selects the vitals rows a C-CDA document exports, so the rows and the
 * average blood pressure built from them cover the same encounters.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use OpenEMR\Common\Database\QueryUtils;

final class CdaVitalsExportQuery
{
    private const ROWS_SQL = <<<'SQL'
        SELECT
            DATE(fe.date) AS date,
            fe.encounter,
            fv.*,
            u.id AS provenance_updated_by,
            f.date AS modifydate
        FROM forms AS f
        JOIN form_encounter AS fe ON fe.encounter = f.encounter AND fe.pid = f.pid
        JOIN form_vitals AS fv ON fv.id = f.form_id
        LEFT JOIN users AS u ON u.username = fv.user
        WHERE f.pid = ? AND f.formdir = 'vitals' AND f.deleted = 0
        SQL;

    /**
     * The patient's vitals rows, newest encounter first.
     *
     * @param list<int> $encounterIds the encounters to export; empty exports every encounter
     * @return list<array<mixed>>
     */
    public function rows(int $pid, array $encounterIds): array
    {
        if ($encounterIds === []) {
            return QueryUtils::fetchRecords(self::ROWS_SQL . ' ORDER BY fe.date DESC', [$pid]);
        }
        return QueryUtils::fetchRecords(
            self::ROWS_SQL . ' AND fe.encounter IN (' . implode(', ', array_fill(0, count($encounterIds), '?')) . ') ORDER BY fe.date DESC',
            [$pid, ...$encounterIds],
        );
    }
}
