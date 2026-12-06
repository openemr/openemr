<?php

/**
 * The stored QuestionnaireResponse that observations are recorded from, as the writer needs it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

final readonly class RecordedResponse
{
    /**
     * @param int $id questionnaire_response.id
     * @param int $encounter 0 when the response is in no encounter
     * @param string $authored when it was answered, Y-m-d H:i:s
     * @param string $status the observations' status: final, or amended for an amended response
     * @param ?string $answeredBy the username of the staff member who answered it; null when the
     *        patient or a caregiver did, so that no practitioner is named as the performer
     * @param string $recordedBy the username of the staff member the observations are recorded for
     */
    public function __construct(
        public int $id,
        public int $pid,
        public int $encounter,
        public string $questionnaireName,
        public string $authored,
        public string $status,
        public ?string $answeredBy,
        public string $recordedBy,
    ) {
    }
}
