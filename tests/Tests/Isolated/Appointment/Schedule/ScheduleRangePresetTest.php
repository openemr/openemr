<?php

/**
 * Isolated ScheduleRangePreset Test
 *
 * The Total Schedule's range menu: today, tomorrow and yesterday are single days, the last days
 * and month end today, a month back stops at a shorter month's last day, and a range longer than
 * a page allows isn't offered.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use DateTimeImmutable;
use OpenEMR\Appointment\Schedule\ScheduleRangePreset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleRangePresetTest extends TestCase
{
    #[DataProvider('rangeProvider')]
    public function testRange(ScheduleRangePreset $preset, string $today, string $from, string $to): void
    {
        [$first, $last] = $preset->range(new DateTimeImmutable($today));

        self::assertSame($from . ' 00:00', $first->format('Y-m-d H:i'));
        self::assertSame($to . ' 00:00', $last->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, array{ScheduleRangePreset, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rangeProvider(): array
    {
        return [
            'today' => [ScheduleRangePreset::Today, '2026-12-20 15:30', '2026-12-20', '2026-12-20'],
            'tomorrow' => [ScheduleRangePreset::Tomorrow, '2026-12-31 15:30', '2027-01-01', '2027-01-01'],
            'yesterday' => [ScheduleRangePreset::Yesterday, '2026-03-01', '2026-02-28', '2026-02-28'],
            'last day' => [ScheduleRangePreset::LastDay, '2026-12-20 15:30', '2026-12-20', '2026-12-20'],
            'last 3 days' => [ScheduleRangePreset::Last3Days, '2026-12-20 15:30', '2026-12-18', '2026-12-20'],
            'last 7 days' => [ScheduleRangePreset::Last7Days, '2026-12-20', '2026-12-14', '2026-12-20'],
            'last month' => [ScheduleRangePreset::LastMonth, '2026-12-20', '2026-11-21', '2026-12-20'],
            'last month across a year' => [ScheduleRangePreset::LastMonth, '2027-01-05', '2026-12-06', '2027-01-05'],
            'last month after a short month' => [ScheduleRangePreset::LastMonth, '2026-03-31', '2026-03-01', '2026-03-31'],
            'last month from a 31st into a 30-day month' => [ScheduleRangePreset::LastMonth, '2026-05-31', '2026-05-01', '2026-05-31'],
        ];
    }

    public function testChoicesThatFit(): void
    {
        $today = new DateTimeImmutable('2026-12-20');

        self::assertSame(
            [
                ['value' => 'today', 'from' => '2026-12-20', 'to' => '2026-12-20'],
                ['value' => 'tomorrow', 'from' => '2026-12-21', 'to' => '2026-12-21'],
                ['value' => 'yesterday', 'from' => '2026-12-19', 'to' => '2026-12-19'],
                ['value' => 'last1d', 'from' => '2026-12-20', 'to' => '2026-12-20'],
                ['value' => 'last3d', 'from' => '2026-12-18', 'to' => '2026-12-20'],
                ['value' => 'last7d', 'from' => '2026-12-14', 'to' => '2026-12-20'],
                ['value' => 'last1m', 'from' => '2026-11-21', 'to' => '2026-12-20'],
            ],
            ScheduleRangePreset::choices($today, 31)
        );
        self::assertSame(['today', 'tomorrow', 'yesterday', 'last1d', 'last3d'], array_column(ScheduleRangePreset::choices($today, 5), 'value'));
    }
}
