<?php

/**
 * One past change to a patient's flag.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class PatientFlagHistoryEntry
{
    /**
     * @param ?string $oldAnswer title of the answer before the change; null when it was unanswered
     * @param ?string $newAnswer title of the answer after the change; null when it was cleared
     * @param ?FlagChangeSource $source what started the change; null for a source this version doesn't know
     */
    public function __construct(
        public FlagDefinitionId $definitionId,
        public ?string $oldAnswer,
        public ?string $newAnswer,
        public string $note,
        public string $changedBy,
        public \DateTimeImmutable $changedAt,
        public ?FlagChangeSource $source,
    ) {
    }
}
