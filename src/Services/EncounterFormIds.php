<?php

/**
 * Hands out the form id that the rows of one encounter form share, so no two forms get the same one.
 *
 * Every writer of these forms takes its id here. One that chose MAX + 1 over the form's table
 * instead could choose the id of a form saved without rows, or the one a save running at the same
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

enum EncounterFormIds
{
    case CarePlan;
    case ClinicalNotes;
    case FunctionalCognitiveStatus;

    public function next(): int
    {
        // generateId() never returns the same id twice. Skip one that a form numbered from its own
        // table, before this enum existed, already uses.
        do {
            $formId = QueryUtils::generateId();
        } while ($this->isUsed($formId));

        return $formId;
    }

    private function isUsed(int $formId): bool
    {
        return QueryUtils::fetchRecords($this->usesSql(), [$formId, $formId]) !== [];
    }

    private function usesSql(): string
    {
        return match ($this) {
            self::CarePlan => <<<'SQL'
                SELECT form_id FROM forms
                WHERE form_id = ? AND formdir = 'care_plan'
                UNION ALL
                SELECT id FROM form_care_plan
                WHERE id = ?
                SQL,
            self::ClinicalNotes => <<<'SQL'
                SELECT form_id FROM forms
                WHERE form_id = ? AND formdir = 'clinical_notes'
                UNION ALL
                SELECT form_id FROM form_clinical_notes
                WHERE form_id = ?
                SQL,
            self::FunctionalCognitiveStatus => <<<'SQL'
                SELECT form_id FROM forms
                WHERE form_id = ? AND formdir = 'functional_cognitive_status'
                UNION ALL
                SELECT id FROM form_functional_cognitive_status
                WHERE id = ?
                SQL,
        };
    }
}
