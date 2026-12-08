<?php

/**
 * When a repeating task's next copy is due.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Task;

use OpenEMR\Task\TaskRecurrence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class TaskRecurrenceTest extends TestCase
{
    private const NOW = '2026-12-06 09:30:00';

    /**
     * @return array<string, array{TaskRecurrence, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nextDueDates(): array
    {
        return [
            'weekly, closed on time' => [TaskRecurrence::Weekly, '2026-12-06 23:59:59', '2026-12-13 23:59:59'],
            'weekly, closed late' => [TaskRecurrence::Weekly, '2026-11-20 23:59:59', '2026-12-11 23:59:59'],
            'every two weeks' => [TaskRecurrence::EveryTwoWeeks, '2026-12-05 17:00:00', '2026-12-19 17:00:00'],
            'monthly' => [TaskRecurrence::Monthly, '2026-12-01 23:59:59', '2027-01-01 23:59:59'],
            'quarterly' => [TaskRecurrence::Quarterly, '2026-12-01 23:59:59', '2027-03-01 23:59:59'],
            'yearly' => [TaskRecurrence::Yearly, '2026-06-30 23:59:59', '2027-06-30 23:59:59'],
            'no due date: from now' => [TaskRecurrence::Daily, null, '2026-12-07 09:30:00'],
            'monthly, closed late, keeps its day' => [TaskRecurrence::Monthly, '2026-10-15 09:00:00', '2026-12-15 09:00:00'],
            'monthly from the 31st: February is not skipped' => [TaskRecurrence::Monthly, '2027-01-31 23:59:59', '2027-02-28 23:59:59'],
            'monthly from the 30th into February' => [TaskRecurrence::Monthly, '2027-01-30 23:59:59', '2027-02-28 23:59:59'],
            'monthly from a month end stays at the month end' => [TaskRecurrence::Monthly, '2027-02-28 17:00:00', '2027-03-31 17:00:00'],
            'quarterly from November 30' => [TaskRecurrence::Quarterly, '2026-11-30 23:59:59', '2027-02-28 23:59:59'],
            'yearly from a leap day' => [TaskRecurrence::Yearly, '2028-02-29 23:59:59', '2029-02-28 23:59:59'],
            'yearly into a leap year keeps the month end' => [TaskRecurrence::Yearly, '2027-02-28 23:59:59', '2028-02-29 23:59:59'],
            'daily, due a thousand years ago' => [TaskRecurrence::Daily, '1000-01-01 23:59:59', '2026-12-06 23:59:59'],
            'weekly, due long ago, keeps its weekday' => [TaskRecurrence::Weekly, '2000-01-01 09:00:00', '2026-12-12 09:00:00'],
            'every two weeks, due long ago, keeps its cycle' => [TaskRecurrence::EveryTwoWeeks, '2000-01-01 09:00:00', '2026-12-12 09:00:00'],
            'monthly, due long ago on a month end' => [TaskRecurrence::Monthly, '1900-01-31 23:59:59', '2026-12-31 23:59:59'],
            'quarterly, due long ago' => [TaskRecurrence::Quarterly, '1900-02-15 08:00:00', '2027-02-15 08:00:00'],
            'yearly, due long ago' => [TaskRecurrence::Yearly, '1900-12-06 09:00:00', '2027-12-06 09:00:00'],
        ];
    }

    /** One interval after the due date, stepped on past now so the next copy isn't already overdue. */
    #[Test]
    #[DataProvider('nextDueDates')]
    public function theNextCopyIsDueOneIntervalOnAndNotInThePast(TaskRecurrence $recurrence, ?string $due, string $expected): void
    {
        $next = $recurrence->nextDue($due === null ? null : new \DateTimeImmutable($due), new \DateTimeImmutable(self::NOW));

        self::assertSame($expected, $next->format('Y-m-d H:i:s'));
    }
}
