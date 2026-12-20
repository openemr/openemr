<?php

/**
 * Isolated TotalScheduleLink Test
 *
 * What the calendar's Total Schedule button opens: the day, week or month in view (a month
 * without the days of the months around it) and the providers in view, once each.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use OpenEMR\Appointment\Schedule\TotalScheduleLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotalScheduleLinkTest extends TestCase
{
    private const PROVIDERS = [['id' => '7'], ['id' => 8], ['id' => '7'], ['id' => '0'], ['name' => 'no id']];

    /**
     * @param array{from: string, to: string, providers: list<int>}|null $expected
     */
    #[DataProvider('viewProvider')]
    public function testView(string $viewtype, string $starting, string $ending, ?array $expected): void
    {
        self::assertSame($expected, TotalScheduleLink::forCalendarView($viewtype, $starting, $ending, self::PROVIDERS));
    }

    /**
     * @return array<string, array{string, string, string, array{from: string, to: string, providers: list<int>}|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function viewProvider(): array
    {
        return [
            'day' => ['day', '03/09/2026', '03/09/2026', ['from' => '2026-03-09', 'to' => '2026-03-09', 'providers' => [7, 8]]],
            'week without leading zeros' => ['week', '3/8/2026', '3/14/2026', ['from' => '2026-03-08', 'to' => '2026-03-14', 'providers' => [7, 8]]],
            'month from the first, not the grid' => ['month', '02/22/2026', '03/31/2026', ['from' => '2026-03-01', 'to' => '2026-03-31', 'providers' => [7, 8]]],
            'month whose grid ends in the next month' => ['month', '03/01/2026', '04/04/2026', ['from' => '2026-03-01', 'to' => '2026-03-31', 'providers' => [7, 8]]],
            'month whose grid starts and ends in other months' => ['month', '02/23/2026', '04/05/2026', ['from' => '2026-03-01', 'to' => '2026-03-31', 'providers' => [7, 8]]],
            'February with no padding' => ['month', '02/01/2026', '02/28/2026', ['from' => '2026-02-01', 'to' => '2026-02-28', 'providers' => [7, 8]]],
            'year has no window' => ['year', '01/01/2026', '01/01/2027', null],
            'no dates' => ['day', '', '', null],
            'ends before it starts' => ['week', '03/14/2026', '03/08/2026', null],
        ];
    }
}
