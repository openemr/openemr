<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cda;

/**
 * Maps an immunization's completion status to the status read by the C-CDA immunization renderer.
 *
 * InternalToCdaConverter exports a "refused" immunization with negationInd="true", so a dose that was
 * not given is not reported as administered.
 */
final class ImmunizationCdaStatus
{
    /**
     * @param ?string $completionStatus immunizations.completion_status: an Immunization_Completion_Status
     *     option id, or "negated" for a not-given dose imported from a C-CDA
     * @return string "refused" for a dose that was not given, otherwise "completed"
     */
    public static function fromCompletionStatus(?string $completionStatus): string
    {
        return match (strtolower(trim($completionStatus ?? ''))) {
            'refused', 'not_administered', 'negated' => 'refused',
            default => 'completed',
        };
    }
}
