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
     * Ends the request with an audited 404 when a saved form's attendance record is not this
     * group's. Does nothing for a new form (id 0).
     */
    public static function requireOwnRecord(int $formId, int $groupId): void
    {
        if ($formId > 0 && !self::hasOwnRecord($formId, $groupId)) {
            AccessDeniedHelper::deny(
                sprintf('Attendance record %d is not for group %d', $formId, $groupId),
                'security-access',
                Response::HTTP_NOT_FOUND,
            );
        }
    }

    /**
     * Whether the form and its attendance record name this group and the same encounter.
     */
    public static function hasOwnRecord(int $formId, int $groupId): bool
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
                AND f.formdir = 'group_attendance'
                AND f.deleted = 0
            LIMIT 1
            SQL,
            [$formId, $groupId],
        );
        return is_array($row);
    }
}
