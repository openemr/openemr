<?php

/**
 * One flag as it stands for one patient: its current answer, or none, and who set it when.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class PatientFlagStatus
{
    /**
     * @param ?FlagOption $answer the current answer; null when unanswered or lapsed
     * @param ?FlagOption $lapsedAnswer the answer that lapsed when it passed its expiry; null otherwise
     */
    public function __construct(
        public FlagDefinition $definition,
        public ?FlagOption $answer,
        public ?FlagOption $lapsedAnswer,
        public string $note,
        public string $updatedBy,
        public ?\DateTimeImmutable $updatedAt,
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * Whether this flag calls for a badge near the patient name.
     */
    public function showsHeaderBadge(): bool
    {
        return $this->definition->showInHeader && $this->answer !== null && $this->answer->showsBadge;
    }
}
