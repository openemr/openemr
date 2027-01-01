<?php

/**
 * Matches a registered group attendance form to its attendance record.
 *
 * Older saves registered a form under an id they had picked before inserting the record, so two
 * saves at once could register the same id for two groups. Only one of them has the record.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\Response;

final class GroupAttendanceForm
{
    /**
     * The id of the attendance form this group's encounter already has, the oldest if several.
     */
    public static function findId(int $groupId, int $encounter): ?int
    {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT f.form_id
            FROM forms AS f
            INNER JOIN form_group_attendance AS a
                ON
                    f.form_id = a.id
                    AND f.therapy_group_id = a.group_id
                    AND f.encounter = a.encounter_id
            WHERE
                f.therapy_group_id = ?
                AND f.encounter = ?
                AND f.formdir = 'group_attendance'
                AND f.deleted = 0
            ORDER BY f.id ASC
            LIMIT 1
            SQL,
            [$groupId, $encounter],
        );
        $formId = is_array($row) ? ($row['form_id'] ?? null) : null;
        return is_numeric($formId) ? (int) $formId : null;
    }

    /**
     * Ends the request with an audited 404 when a saved form's attendance record is not this
     * group's, for this encounter. Does nothing for a new form (id 0).
     */
    public static function requireOwnRecord(int $formId, int $groupId, int $encounter): void
    {
        if ($formId > 0 && !self::hasOwnRecord($formId, $groupId, $encounter)) {
            AccessDeniedHelper::deny(
                sprintf('Attendance record %d is not for group %d, encounter %d', $formId, $groupId, $encounter),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
    }

    /**
     * Whether the form and its attendance record both name this group and encounter.
     */
    public static function hasOwnRecord(int $formId, int $groupId, int $encounter): bool
    {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT f.id
            FROM forms AS f
            INNER JOIN form_group_attendance AS a
                ON
                    f.form_id = a.id
                    AND f.therapy_group_id = a.group_id
                    AND f.encounter = a.encounter_id
            WHERE
                f.form_id = ?
                AND f.therapy_group_id = ?
                AND f.encounter = ?
                AND f.formdir = 'group_attendance'
                AND f.deleted = 0
            LIMIT 1
            SQL,
            [$formId, $groupId, $encounter],
        );
        return is_array($row);
    }
}
