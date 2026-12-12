<?php

/**
 * PatientFlagService for isolated tests: serves the statuses and history it is given and records
 * changes instead of touching the database. A change is refused when $refuseWith is set.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\PatientFlags;

use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;
use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeSource;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagChange;
use OpenEMR\Services\PatientFlags\PatientFlagChangeNotAnnouncedException;
use OpenEMR\Services\PatientFlags\PatientFlagHistoryEntry;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Services\PatientFlags\PatientFlagRefusedException;
use OpenEMR\Services\PatientFlags\PatientFlagService;
use OpenEMR\Services\PatientFlags\PatientFlagStatus;
use OpenEMR\Services\PatientFlags\PatientId;
use OpenEMR\Services\PatientFlags\UserId;

class FakePatientFlagService extends PatientFlagService
{
    /** @var list<PatientFlagStatus> */
    public array $statuses = [];
    /** @var list<PatientFlagHistoryEntry> */
    public array $history = [];
    /** @var list<array{PatientFlagChange, UserId}> */
    public array $changes = [];
    public ?PatientFlagRefusal $refuseWith = null;
    /** Saves the change, then fails as a throwing PatientFlagChangedEvent listener would. */
    public bool $failToAnnounce = false;

    public function __construct()
    {
    }

    public function flagsForPatient(PatientId $pid): array
    {
        return $this->statuses;
    }

    public function historyForPatient(PatientId $pid, int $limitPerFlag = 50): array
    {
        return $this->history;
    }

    public function setFlag(PatientFlagChange $change, UserId $userId): void
    {
        if ($this->refuseWith !== null) {
            throw new PatientFlagRefusedException($this->refuseWith);
        }
        $this->changes[] = [$change, $userId];
        if ($this->failToAnnounce) {
            throw new PatientFlagChangeNotAnnouncedException(
                new PatientFlagChangedEvent(
                    $change->pid,
                    $change->definitionId,
                    null,
                    $change->optionId,
                    null,
                    $userId,
                    FlagChangeSource::Staff,
                    null,
                    new \DateTimeImmutable('2026-03-01 09:00:00'),
                    null,
                ),
                new \RuntimeException('listener failed'),
            );
        }
    }

    /**
     * A Yes/No flag with the given id, Yes showing a badge of the given color.
     */
    public static function definition(int $id, string $title, bool $showInHeader = true, BadgeStyle $style = BadgeStyle::Danger): FlagDefinition
    {
        $definitionId = new FlagDefinitionId($id);

        return new FlagDefinition(
            id: $definitionId,
            uuid: null,
            title: $title,
            description: '',
            abbreviation: strtoupper(substr($title, 0, 2)),
            codeSystem: null,
            code: null,
            acoSpec: '',
            requiresReason: false,
            validForDays: null,
            showInHeader: $showInHeader,
            seq: $id,
            active: true,
            options: [
                new FlagOption(new FlagOptionId($id * 10 + 1), $definitionId, 'Yes', 10, false, true, $style, 'Check it', null, true),
                new FlagOption(new FlagOptionId($id * 10 + 2), $definitionId, 'No', 20, true, false, null, '', null, true),
            ],
        );
    }

    /**
     * The flag answered with its option titled $answer, or unanswered when null.
     */
    public static function status(FlagDefinition $definition, ?string $answer): PatientFlagStatus
    {
        $option = null;
        foreach ($definition->options as $candidate) {
            if ($candidate->title === $answer) {
                $option = $candidate;
            }
        }

        return new PatientFlagStatus(
            definition: $definition,
            answer: $option,
            lapsedAnswer: null,
            note: $option === null ? '' : 'Because',
            updatedBy: $option === null ? '' : 'Pat Staff',
            updatedAt: $option === null ? null : new \DateTimeImmutable('2026-03-01 09:00:00'),
            expiresAt: null,
        );
    }
}
