<?php

/**
 * Isolated CalendarHoverDetails Test
 *
 * The phones and Flow Board room the hover boxes show come from two queries for the whole
 * view, and are added to each event they belong to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar\ViewModel;

use OpenEMR\PostCalendar\ViewModel\CalendarHoverDetails;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('postcalendar')]
final class CalendarHoverDetailsTest extends TestCase
{
    public function testRoomsAndPhonesAreAddedToTheirEvents(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            static function (string $sql, array $binds) use (&$queries): array {
                $queries[] = [$sql, $binds];
                if (str_contains($sql, 'list_options')) {
                    return [['pc_eid' => '60', 'title' => 'Room 2']];
                }
                return [['pid' => '12', 'phone_cell' => ' 555-0101 ', 'phone_home' => null]];
            },
            static fn(string $title): string => 'xl:' . $title
        );

        $result = $details->attach([
            '2026-03-09' => [
                ['eid' => '60', 'pid' => '12'],
                ['eid' => '61', 'pid' => '0'],
            ],
            '2026-03-10' => [
                ['eid' => '62', 'pid' => '12'],
            ],
        ]);

        $this->assertCount(2, $queries);
        $this->assertSame([60, 61, 62], $queries[0][1]);
        $this->assertStringContainsString('IN (?,?,?)', $queries[0][0]);
        $this->assertSame([12], $queries[1][1]);
        $this->assertSame([
            '2026-03-09' => [
                ['eid' => '60', 'pid' => '12', 'hover_room' => 'xl:Room 2', 'hover_phone_cell' => '555-0101', 'hover_phone_home' => ''],
                ['eid' => '61', 'pid' => '0'],
            ],
            '2026-03-10' => [
                ['eid' => '62', 'pid' => '12', 'hover_phone_cell' => '555-0101', 'hover_phone_home' => ''],
            ],
        ], $result);
    }

    public function testNothingIsQueriedWhenTheHoverBoxIsOff(): void
    {
        $queries = 0;
        $fetch = static function (string $sql, array $binds) use (&$queries): array {
            $queries++;
            return [];
        };
        $translate = static fn(string $title): string => $title;
        $events = ['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'patient_dob' => '1970-01-02', 'patient_age' => '56', 'patient_address' => '1 Main St'],
        ]];

        $allowed = new CalendarHoverDetails($fetch, $translate, withBoxDetails: false);
        $this->assertSame($events, $allowed->attach($events));

        // A user without patients/demo still gets no patient details, in the tooltip either.
        $restricted = new CalendarHoverDetails($fetch, $translate, withPatientDetails: false, withBoxDetails: false);
        $this->assertSame(['2026-03-09' => [['eid' => '60', 'pid' => '12']]], $restricted->attach($events));

        $this->assertSame(0, $queries);
    }

    public function testWithoutDemographicsAccessNoPhonesAndNoBirthDateAgeOrAddress(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            static function (string $sql, array $binds) use (&$queries): array {
                $queries[] = $sql;
                return str_contains($sql, 'list_options') ? [['pc_eid' => '60', 'title' => 'Room 2']] : [];
            },
            static fn(string $title): string => $title,
            false
        );

        $result = $details->attach(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'patient_dob' => '1976-09-19', 'patient_age' => '50', 'patient_address' => '365 Nader Forge'],
            ['eid' => '61', 'pid' => '13', 'busy_only' => true, 'patient_dob' => '1980-01-01'],
        ]]);

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('list_options', $queries[0]);
        $this->assertSame(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'hover_room' => 'Room 2'],
            ['eid' => '61', 'pid' => '13', 'busy_only' => true],
        ]], $result);
    }

    public function testABusyOnlyEventGetsNoPhones(): void
    {
        $queries = 0;
        $details = new CalendarHoverDetails(static function () use (&$queries): array {
            $queries++;
            return [['pid' => '12', 'phone_cell' => '555-0101', 'phone_home' => '']];
        });

        $busy = ['eid' => '60', 'pid' => '12', 'busy_only' => true];
        $this->assertSame(['2026-03-09' => [$busy]], $details->attach(['2026-03-09' => [$busy]]));
        $this->assertSame(0, $queries);
    }

    public function testNoEventsRunNoQueries(): void
    {
        $details = new CalendarHoverDetails(static function (): array {
            self::fail('No query expected');
        });

        $this->assertSame(['2026-03-09' => []], $details->attach(['2026-03-09' => []]));
    }

    public function testEventsWithoutPatientsSkipThePhoneQuery(): void
    {
        $count = 0;
        $details = new CalendarHoverDetails(static function () use (&$count): array {
            $count++;
            return [];
        });

        $details->attach(['2026-03-09' => [['eid' => '70', 'pid' => '0']]]);

        $this->assertSame(1, $count);
    }
}
