<?php

/**
 * Isolated CalendarHoverDetails Test
 *
 * The phones, Flow Board room and confirmation the hover boxes show come from a few queries for
 * the whole view, and are added to each event they belong to.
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
    /**
     * Answers each of the queries with its rows, and records what was asked.
     *
     * @param list<array{string, list<int|string>}> $queries
     * @param list<array<string, mixed>> $rooms
     * @param list<array<string, mixed>> $confirmations
     * @param list<array<string, mixed>> $choices
     * @param list<array<string, mixed>> $phones
     * @return callable(string, list<int|string>): list<array<string, mixed>>
     */
    private static function database(array &$queries, array $rooms = [], array $confirmations = [], array $choices = [], array $phones = []): callable
    {
        return static function (string $sql, array $binds) use (&$queries, $rooms, $confirmations, $choices, $phones): array {
            $queries[] = [$sql, $binds];
            return match (true) {
                str_contains($sql, '`pc_room`') => $rooms,
                str_contains($sql, '`pc_confirmation`') => $confirmations,
                str_contains($sql, '`list_options`') => $choices,
                default => $phones,
            };
        };
    }

    public function testRoomsAndPhonesAreAddedToTheirEvents(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            self::database(
                $queries,
                rooms: [['pc_eid' => '60', 'title' => 'Room 2']],
                phones: [['pid' => '12', 'phone_cell' => ' 555-0101 ', 'phone_home' => null]]
            ),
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

    public function testWithoutDemographicsAccessNoPhonesAndNoBirthDateAgeOrAddress(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            self::database($queries, rooms: [['pc_eid' => '60', 'title' => 'Room 2']]),
            static fn(string $title): string => $title,
            false
        );

        $result = $details->attach(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'patient_dob' => '1976-09-19', 'patient_age' => '50', 'patient_address' => '365 Nader Forge'],
            ['eid' => '61', 'pid' => '13', 'busy_only' => true, 'patient_dob' => '1980-01-01'],
        ]]);

        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('patient_data', implode(' ', array_column($queries, 0)));
        $this->assertSame(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'hover_room' => 'Room 2'],
            ['eid' => '61', 'pid' => '13', 'busy_only' => true],
        ]], $result);
    }

    public function testAPatientsAppointmentGetsItsConfirmationWhileTheListIsInUse(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            self::database(
                $queries,
                confirmations: [['pc_eid' => '60', 'pc_confirmation' => 'L/M'], ['pc_eid' => '62', 'pc_confirmation' => 'Q']],
                choices: [['option_id' => 'Y', 'title' => 'Confirmed'], ['option_id' => 'L/M', 'title' => 'Left message']]
            ),
            static fn(string $title): string => 'xl:' . $title,
            withConfirmations: true
        );

        $result = $details->attach(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12'],
            ['eid' => '61', 'pid' => '13'],
            ['eid' => '62', 'pid' => '14'],
            ['eid' => '63', 'pid' => '0'],
        ]]);

        $this->assertSame(['apptconfirm'], $queries[2][1]);
        // A code no longer in the list shows as itself.
        $this->assertSame(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'hover_confirmation' => 'L/M', 'hover_confirmation_text' => 'L/M – xl:Left message'],
            ['eid' => '61', 'pid' => '13', 'hover_confirmation' => '', 'hover_confirmation_text' => ''],
            ['eid' => '62', 'pid' => '14', 'hover_confirmation' => 'Q', 'hover_confirmation_text' => 'Q'],
            ['eid' => '63', 'pid' => '0'],
        ]], $result);
    }

    public function testWithNoConfirmationInUseOnlyAnAppointmentThatHasOneGetsTheLine(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(
            self::database($queries, confirmations: [['pc_eid' => '60', 'pc_confirmation' => 'Y']]),
            withConfirmations: true
        );

        $result = $details->attach(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12'],
            ['eid' => '61', 'pid' => '13'],
        ]]);

        $this->assertSame(['2026-03-09' => [
            ['eid' => '60', 'pid' => '12', 'hover_confirmation' => 'Y', 'hover_confirmation_text' => 'Y'],
            ['eid' => '61', 'pid' => '13'],
        ]], $result);
    }

    public function testWithConfirmationsSwitchedOffNoneIsLoadedOrOffered(): void
    {
        $queries = [];
        $details = new CalendarHoverDetails(self::database(
            $queries,
            confirmations: [['pc_eid' => '60', 'pc_confirmation' => 'Y']],
            choices: [['option_id' => 'Y', 'title' => 'Confirmed']]
        ));

        $result = $details->attach(['2026-03-09' => [['eid' => '60', 'pid' => '12']]]);

        $this->assertSame(['2026-03-09' => [['eid' => '60', 'pid' => '12']]], $result);
        $this->assertStringNotContainsString('pc_confirmation', implode(' ', array_column($queries, 0)));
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
