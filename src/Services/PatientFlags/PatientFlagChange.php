<?php

/**
 * A requested change to one of a patient's flags: a new answer, or clearing it, with a reason.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class PatientFlagChange
{
    public string $note;

    /**
     * @param ?FlagOptionId $optionId the new answer; null clears the flag
     */
    public function __construct(
        public int $pid,
        public FlagDefinitionId $definitionId,
        public ?FlagOptionId $optionId,
        string $note,
    ) {
        if ($pid <= 0) {
            throw new PatientFlagRefusedException(PatientFlagRefusal::PatientNotFound);
        }
        $this->note = trim($note);
    }
}
