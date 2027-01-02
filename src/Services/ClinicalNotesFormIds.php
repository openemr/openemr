<?php

/**
 * Hands out the form_id that a Clinical Notes form's notes share, so no two forms get the same one.
 *
 * Every writer of these forms takes its id here. One that chose MAX + 1 over form_clinical_notes
 * instead could choose the id of a form saved without notes, or the one a save running at the same
 * time had just taken.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ClinicalNotesFormIds
{
    public function next(): int
    {
        // generateId() never returns the same id twice. Skip one that a form numbered from
        // form_clinical_notes, before this class existed, already uses.
        do {
            $formId = QueryUtils::generateId();
        } while ($this->isUsed($formId));

        return $formId;
    }

    private function isUsed(int $formId): bool
    {
        $used = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT form_id FROM forms
            WHERE form_id = ? AND formdir = 'clinical_notes'
            UNION ALL
            SELECT form_id FROM form_clinical_notes
            WHERE form_id = ?
            SQL,
            [$formId, $formId]
        );
        return $used !== [];
    }
}
