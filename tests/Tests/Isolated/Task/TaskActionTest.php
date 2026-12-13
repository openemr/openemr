<?php

/**
 * What the task list lets a person do to a task, and that every move keeps to FHIR's Task state
 * machine as the FHIR API enforces it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use OpenEMR\Task\TaskAction;
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskActionTest extends TestCase
{
    /**
     * @return array<string, array{TaskStatus, list<TaskAction>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function actionsByStatus(): array
    {
        return [
            'to do' => [TaskStatus::Requested, [TaskAction::Accept, TaskAction::Start, TaskAction::Hold, TaskAction::Complete, TaskAction::Cancel]],
            'taken' => [TaskStatus::Accepted, [TaskAction::Start, TaskAction::Hold, TaskAction::Complete, TaskAction::Cancel]],
            'in progress' => [TaskStatus::InProgress, [TaskAction::Hold, TaskAction::Complete, TaskAction::Cancel]],
            'on hold' => [TaskStatus::OnHold, [TaskAction::Resume, TaskAction::Complete, TaskAction::Cancel]],
            'done' => [TaskStatus::Completed, []],
            'cancelled' => [TaskStatus::Cancelled, []],
            'a draft is no one\'s work yet' => [TaskStatus::Draft, []],
        ];
    }

    /**
     * @param list<TaskAction> $expected
     */
    #[Test]
    #[DataProvider('actionsByStatus')]
    public function eachStatusOffersItsActions(TaskStatus $status, array $expected): void
    {
        self::assertSame($expected, TaskAction::availableFor($status));
    }

    /** Every move the list offers is one FhirTaskWriteRules::transitionProblem() allows. */
    #[Test]
    public function noActionMovesATaskTheFhirApiWouldRefuse(): void
    {
        foreach (TaskStatus::cases() as $status) {
            foreach (TaskAction::availableFor($status) as $action) {
                self::assertNull(
                    FhirTaskWriteRules::transitionProblem($status->value, $action->target()->value),
                    $action->value . ' from ' . $status->value
                );
                self::assertTrue($status->isOpen(), 'only open tasks are acted on');
            }
        }
    }

    /** Each action's own status, so a change to one fails here even where the FHIR rules allow it. */
    #[Test]
    public function eachActionMovesATaskToItsOwnStatus(): void
    {
        $targets = [];
        foreach (TaskAction::cases() as $action) {
            $targets[$action->value] = $action->target();
        }
        self::assertSame([
            'accept' => TaskStatus::Accepted,
            'start' => TaskStatus::InProgress,
            'hold' => TaskStatus::OnHold,
            'resume' => TaskStatus::InProgress,
            'complete' => TaskStatus::Completed,
            'cancel' => TaskStatus::Cancelled,
        ], $targets);
    }

    #[Test]
    public function aHoldOrCancellationNeedsAReasonAndTakingOrStartingClaimsTheTask(): void
    {
        self::assertSame([TaskAction::Hold, TaskAction::Cancel], array_values(array_filter(TaskAction::cases(), static fn(TaskAction $a): bool => $a->needsReason())));
        self::assertSame([TaskAction::Accept, TaskAction::Start], array_values(array_filter(TaskAction::cases(), static fn(TaskAction $a): bool => $a->claims())));
    }

    /** The open statuses exclude the final ones. */
    #[Test]
    public function theOpenStatusesAreTheOnesSomeoneStillWorks(): void
    {
        self::assertSame(['requested', 'received', 'accepted', 'ready', 'in-progress', 'on-hold'], TaskStatus::openValues());
        foreach (FhirTaskWriteRules::FINAL_STATUSES as $final) {
            self::assertFalse(TaskStatus::from($final)->isOpen(), $final);
        }
    }

    #[Test]
    public function prioritiesRankMostPressingFirst(): void
    {
        $ranked = TaskPriority::cases();
        usort($ranked, static fn(TaskPriority $a, TaskPriority $b): int => $a->rank() <=> $b->rank());
        self::assertSame([TaskPriority::Stat, TaskPriority::Asap, TaskPriority::Urgent, TaskPriority::Routine], $ranked);
    }
}
