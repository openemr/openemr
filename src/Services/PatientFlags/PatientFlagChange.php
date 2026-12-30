<?php

/**
 * A requested change to one of a patient's flags: a new answer, or clearing it, with a reason,
 * and what started it.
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
     * @param FlagChangeSource $source what started the change; a user, unless the caller says otherwise
     * @param ?int $sourceId the record that started it, such as the questionnaire response; null when there is none
     */
    public function __construct(
        public PatientId $pid,
        public FlagDefinitionId $definitionId,
        public ?FlagOptionId $optionId,
        string $note,
        public FlagChangeSource $source = FlagChangeSource::Staff,
        public ?int $sourceId = null,
    ) {
        if ($sourceId !== null && $sourceId <= 0) {
            throw new \DomainException('A flag change source id must be positive');
        }
        $this->note = trim($note);
    }
}
