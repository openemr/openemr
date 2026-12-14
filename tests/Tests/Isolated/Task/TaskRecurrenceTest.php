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

    /**
     * @return array<string, array{TaskRecurrence, string, int, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function seriesOnTheirOwnDay(): array
    {
        return [
            'the 30th: back to the 30th after February' => [TaskRecurrence::Monthly, '2027-01-30', 30, ['2027-02-28', '2027-03-30', '2027-04-30', '2027-05-30']],
            'the 29th: back to the 29th after February' => [TaskRecurrence::Monthly, '2027-01-29', 29, ['2027-02-28', '2027-03-29']],
            'the 31st: each month\'s last day' => [TaskRecurrence::Monthly, '2027-01-31', 31, ['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31']],
            'the 30th, quarterly' => [TaskRecurrence::Quarterly, '2026-11-30', 30, ['2027-02-28', '2027-05-30']],
            'a leap day, yearly' => [TaskRecurrence::Yearly, '2028-02-29', 29, ['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29']],
            'the 28th of February, yearly: not the leap day' => [TaskRecurrence::Yearly, '2027-02-28', 28, ['2028-02-28']],
            'moved off its day since: follows the new day' => [TaskRecurrence::Monthly, '2027-03-15', 30, ['2027-04-15', '2027-05-15']],
            'weekly: the day of the month is not used' => [TaskRecurrence::Weekly, '2027-01-30', 30, ['2027-02-06', '2027-02-13']],
        ];
    }

    /**
     * A series given its own day goes back to it once a month has that day, instead of staying on the
     * last day of the month after a short one.
     *
     * @param list<string> $expected each next due date in turn
     */
    #[Test]
    #[DataProvider('seriesOnTheirOwnDay')]
    public function aSeriesKeepsItsOwnDay(TaskRecurrence $recurrence, string $first, int $day, array $expected): void
    {
        $due = new \DateTimeImmutable($first . ' 23:59:59');
        $dates = [];
        foreach ($expected as $ignored) {
            $due = $recurrence->nextDue($due, new \DateTimeImmutable(self::NOW), $day);
            $dates[] = $due->format('Y-m-d');
        }

        self::assertSame($expected, $dates);
    }

    /**
     * The day a series goes on with: the stored day while the due date is on it (or on a short
     * month's last day short of it); otherwise the due date's own day, or 31 for a month's last day.
     */
    #[Test]
    #[DataProvider('seriesDays')]
    public function aSeriesGoesOnWithTheDayItIsOn(TaskRecurrence $recurrence, ?string $due, ?int $stored, ?int $expected): void
    {
        self::assertSame($expected, $recurrence->seriesDay($due === null ? null : new \DateTimeImmutable($due), $stored));
    }

    /**
     * @return array<string, array{TaskRecurrence, ?string, ?int, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function seriesDays(): array
    {
        return [
            'on its day' => [TaskRecurrence::Monthly, '2027-01-30', 30, 30],
            'on February\'s last day short of it' => [TaskRecurrence::Monthly, '2027-02-28', 30, 30],
            'none stored, mid-month' => [TaskRecurrence::Monthly, '2027-01-15', null, 15],
            'none stored, on the 31st' => [TaskRecurrence::Monthly, '2027-01-31', null, 31],
            'none stored, on February\'s last day' => [TaskRecurrence::Monthly, '2027-02-28', null, 31],
            'moved off its day' => [TaskRecurrence::Monthly, '2027-01-29', 30, 29],
            'moved to a month\'s last day' => [TaskRecurrence::Quarterly, '2027-04-30', 15, 31],
            'a repeat by days' => [TaskRecurrence::Weekly, '2027-01-30', 30, null],
            'no due date' => [TaskRecurrence::Monthly, null, 30, null],
        ];
    }

    /** Which repeats are by calendar months, so a day of the month is kept for them. */
    #[Test]
    public function onlyCalendarMonthRepeatsUseADayOfTheMonth(): void
    {
        self::assertSame(
            [false, false, false, true, true, true],
            array_map(static fn(TaskRecurrence $r): bool => $r->byMonths(), TaskRecurrence::cases())
        );
    }
}
