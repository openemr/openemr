<?php

/**
 * One stored kind of patient flag (a patient_flag_definition row) with its answers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class FlagDefinition
{
    /**
     * @param ?string $uuid the definition's uuid as a string, null for a row created outside the service
     * @param ?int $validForDays days an answer lasts; null never lapses
     * @param list<FlagOption> $options answers in display order, retired ones included
     */
    public function __construct(
        public FlagDefinitionId $id,
        public ?string $uuid,
        public string $title,
        public string $description,
        public string $abbreviation,
        public ?string $codeSystem,
        public ?string $code,
        public string $acoSpec,
        public bool $requiresReason,
        public ?int $validForDays,
        public bool $showInHeader,
        public bool $showOnFlowBoard,
        public int $seq,
        public bool $active,
        public array $options,
    ) {
    }

    /**
     * @return list<FlagOption> the answers staff can still choose
     */
    public function activeOptions(): array
    {
        return array_values(array_filter($this->options, static fn(FlagOption $option): bool => $option->active));
    }
}
