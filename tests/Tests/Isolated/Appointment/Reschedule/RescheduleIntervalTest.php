<?php

/**
 * Isolated RescheduleInterval Test
 *
 * The hover box's preset reschedule dates: weeks keep the day of the week, months keep the day
 * of the month or take the month's last day.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use DateTimeImmutable;
use OpenEMR\Appointment\Reschedule\RescheduleInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class RescheduleIntervalTest extends TestCase
{
    /**
     * @return array<string, array{RescheduleInterval, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function intervalProvider(): array
    {
        return [
            '1 week' => [RescheduleInterval::OneWeek, '2026-03-09', '2026-03-16'],
            '2 weeks across a month' => [RescheduleInterval::TwoWeeks, '2026-03-23', '2026-04-06'],
            '4 weeks across a year' => [RescheduleInterval::FourWeeks, '2026-12-14', '2027-01-11'],
            '4 weeks across the spring clock change' => [RescheduleInterval::FourWeeks, '2026-03-02', '2026-03-30'],
            '2 months' => [RescheduleInterval::TwoMonths, '2026-03-09', '2026-05-09'],
            '2 months to a shorter month' => [RescheduleInterval::TwoMonths, '2026-12-31', '2027-02-28'],
            '2 months to February in a leap year' => [RescheduleInterval::TwoMonths, '2027-12-30', '2028-02-29'],
            '2 months from a month end to a longer month' => [RescheduleInterval::TwoMonths, '2026-02-28', '2026-04-28'],
        ];
    }

    #[DataProvider('intervalProvider')]
    public function testTheDateAfterAnInterval(RescheduleInterval $interval, string $from, string $expected): void
    {
        $this->assertSame($expected, $interval->after(new DateTimeImmutable($from))->format('Y-m-d'));
    }

    public function testTheMenuLabels(): void
    {
        $this->assertSame(
            ['R/S 1 week', 'R/S 2 weeks', 'R/S 4 weeks', 'R/S 2 months'],
            array_map(static fn(RescheduleInterval $interval): string => $interval->label(), RescheduleInterval::cases())
        );
    }
}
