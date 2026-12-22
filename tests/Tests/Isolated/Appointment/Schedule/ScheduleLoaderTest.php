<?php

/**
 * Isolated ScheduleLoader Test
 *
 * Reading a schedule with the database replaced: providers with a calendar in the order asked
 * for, one query for the patients and one for the next appointments, each patient's earliest
 * next appointment, the primary insurance that started last, ages on the schedule's date, and
 * no details (nor an insurance query) for a user who may not read demographics.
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
use DomainException;
use OpenEMR\Appointment\Schedule\ScheduleAppointment;
use OpenEMR\Appointment\Schedule\ScheduleAssembler;
use OpenEMR\Appointment\Schedule\ScheduleLoader;
use OpenEMR\Appointment\VisitList\VisitListService;
use PHPUnit\Framework\TestCase;

final class ScheduleLoaderTest extends TestCase
{
    /** @var list<array{string, list<int|string>}> */
    private array $queries = [];

    /** @var list<array{string, string, string, list<int|string>, int}> */
    private array $eventCalls = [];

    /** @var list<array<string, string>> */
    private array $events = [];

    /** @var list<array<string, string>> */
    private array $nextEvents = [];

    /** @var list<array<string, string>> the facility user's facilities, as the database answers */
    private array $facilityRows = [];

    private function loader(?int $facilityUserId = null): ScheduleLoader
    {
        $none = static fn(): array => [];
        return new ScheduleLoader(
            new VisitListService(fetchRecords: $none, fetchEvents: $none),
            new ScheduleAssembler(),
            function (string $from, string $to, string $where, array $binds, int $nextX): array {
                $this->eventCalls[] = [$from, $to, $where, $binds, $nextX];
                return $nextX === 0 ? $this->events : $this->nextEvents;
            },
            function (string $sql, array $binds): array {
                $this->queries[] = [$sql, $binds];
                if (str_contains($sql, 'UNION')) {
                    return $this->facilityRows;
                }
                if (str_contains($sql, 'FROM `users`') && str_contains($sql, '`users_facility`')) {
                    // As the database answers when provider 8 works only at another facility.
                    return [['id' => '7', 'fname' => 'Pat', 'lname' => 'First']];
                }
                if (str_contains($sql, 'FROM `users`')) {
                    return [
                        ['id' => '8', 'fname' => 'Sam', 'lname' => 'Second'],
                        ['id' => '7', 'fname' => 'Pat', 'lname' => 'First'],
                    ];
                }
                if (str_contains($sql, 'FROM `patient_data`')) {
                    return [[
                        'pid' => '10', 'pubpid' => 'P10', 'fname' => 'Jane', 'mname' => '', 'lname' => 'Doe',
                        'DOB' => '1950-06-01', 'street' => '1 Main St', 'street_line_2' => '', 'city' => 'Springfield',
                        'state' => 'IL', 'postal_code' => '62701', 'phone_home' => '555-0100', 'phone_cell' => '',
                        'phone_biz' => '', 'ss' => '123-45-6789',
                    ]];
                }
                if (str_contains($sql, 'FROM `insurance_data`')) {
                    return [
                        ['pid' => '10', 'date' => '2024-01-01', 'policy_number' => 'OLD1', 'name' => 'Old Plan'],
                        ['pid' => '10', 'date' => '2026-01-01', 'policy_number' => 'MA001', 'name' => 'Medicare'],
                    ];
                }
                if (str_contains($sql, '`list_options`')) {
                    return [['option_id' => '-', 'title' => 'None', 'notes' => 'FFFFFF|0']];
                }
                return [];
            },
            static fn(string $title): string => $title,
            static fn(string $name): string => $name,
            $facilityUserId,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function event(int $eid, string $date, string $time, string $provider = 'Pat'): array
    {
        return [
            'pc_eid' => (string) $eid, 'pid' => '10', 'uprovider_id' => '7', 'pc_eventDate' => $date,
            'pc_startTime' => $time, 'pc_catname' => 'Office Visit', 'pc_apptstatus' => '-', 'pc_hometext' => '',
            'pc_gid' => '0', 'ufname' => $provider, 'ulname' => 'First',
        ];
    }

    public function testProvidersWithACalendarInTheOrderAskedFor(): void
    {
        $loader = $this->loader();

        self::assertSame([7 => 'Pat First', 8 => 'Sam Second'], $loader->providers([7, 8, 9, 7, 0]));
        self::assertSame([7, 8, 9], $this->queries[0][1]);
        self::assertSame([], $loader->providers([0]));
        self::assertCount(1, $this->queries);
        self::assertStringNotContainsString('users_facility', $this->queries[0][0]);
    }

    public function testAUserLimitedToTheirFacilitiesSeesOnlyTheirProviders(): void
    {
        $loader = $this->loader(42);

        self::assertSame([7 => 'Pat First'], $loader->providers([7, 8]));
        [$sql, $binds] = $this->queries[0];
        // The provider list, then the user twice: whether they have facilities of their own, and which.
        self::assertSame([7, 8, 42, 42], $binds);
        self::assertStringContainsString('`p`.`id` IN (?,?)', $sql);
        // The user's facilities: their default one and any added in Users.
        self::assertStringContainsString('`f`.`id` = `me`.`facility_id`', $sql);
        self::assertStringContainsString('`mine`.`table_id` = `me`.`id`', $sql);
        // The provider's: the same two.
        self::assertStringContainsString('`f`.`id` = `p`.`facility_id`', $sql);
        self::assertStringContainsString('`theirs`.`table_id` = `p`.`id`', $sql);
        // A user with no facilities of their own isn't limited (getUserFacilities()).
        self::assertStringContainsString('NOT EXISTS', $sql);
    }

    public function testASchedule(): void
    {
        $this->events = [self::event(1, '2026-03-09', '08:00:00')];
        $this->nextEvents = [
            self::event(5, '2026-05-01', '09:00:00', 'Later'),
            self::event(4, '2026-04-01', '10:00:00', 'Sooner'),
            self::event(3, '2026-03-09', '15:00:00', 'Same day'),
        ];
        $date = new DateTimeImmutable('2026-03-09');

        $dataset = $this->loader()->load($date, $date, [7 => 'Pat First'], true);

        $appointment = $dataset->providerDays[0]->items[0];
        self::assertInstanceOf(ScheduleAppointment::class, $appointment);
        self::assertSame('Doe, Jane', $appointment->patient->name());
        self::assertSame(75, $appointment->patient->details?->age);
        self::assertSame('Springfield', $appointment->patient->details->city);
        self::assertSame('123-45-6789', $appointment->patient->details->ssn);
        self::assertSame('Medicare', $appointment->patient->details->insuranceName);
        self::assertSame('MA001', $appointment->patient->details->insuranceId);
        $insuranceQueries = array_values(array_filter($this->queries, static fn(array $query): bool => str_contains($query[0], 'insurance_data')));
        self::assertCount(1, $insuranceQueries);
        self::assertSame([10, '2026-03-09', '2026-03-09'], $insuranceQueries[0][1]);
        self::assertSame('None', $appointment->status->title);
        self::assertSame('2026-04-01 10:00', $appointment->nextAppointment?->start->format('Y-m-d H:i'));
        self::assertSame('Sooner First', $appointment->nextAppointment->providerName);

        self::assertSame(['2026-03-09', '2026-03-09', ' AND e.pc_eventstatus = 1 AND e.pc_aid IN (?)', ['7'], 0], $this->eventCalls[0]);
        [$from, , $where, $binds, $nextX] = $this->eventCalls[1];
        self::assertSame('2026-03-10', $from);
        self::assertSame(1, $nextX);
        self::assertStringContainsString('e.pc_pid IN (?)', $where);
        self::assertSame(['10', 'x', '%', '?'], $binds);
        self::assertCount(2, $this->eventCalls);
    }

    public function testEveryProviderTheCalendarOffersInTheDatabasesOrder(): void
    {
        $loader = $this->loader();

        self::assertSame([8 => 'Sam Second', 7 => 'Pat First'], $loader->calendarProviders());
        self::assertStringContainsString('ORDER BY `lname`, `fname`', $this->queries[0][0]);
        self::assertSame([8, 7], $this->queries[1][1]);
    }

    public function testCalendarProvidersFollowTheFacilityRule(): void
    {
        self::assertSame([7 => 'Pat First'], $this->loader(42)->calendarProviders());
    }

    public function testARangeLeavesOutNextAppointmentsWhenAsked(): void
    {
        $this->events = [self::event(1, '2026-03-09', '08:00:00'), self::event(2, '2026-03-10', '08:00:00')];
        $this->nextEvents = [self::event(4, '2026-04-01', '10:00:00')];

        $dataset = $this->loader()->load(
            new DateTimeImmutable('2026-03-09'),
            new DateTimeImmutable('2026-03-10'),
            [7 => 'Pat First'],
            true,
            withNextAppointments: false,
        );

        self::assertSame(2, $dataset->appointmentCount());
        self::assertCount(1, $this->eventCalls);
        foreach ($dataset->providerDays as $providerDay) {
            foreach ($providerDay->items as $item) {
                self::assertInstanceOf(ScheduleAppointment::class, $item);
                self::assertNull($item->nextAppointment);
            }
        }
    }

    public function testNoDetailsWhenTheUserMayNotReadDemographics(): void
    {
        $this->events = [self::event(1, '2026-03-09', '08:00:00')];
        $date = new DateTimeImmutable('2026-03-09');

        $appointment = $this->loader()->load($date, $date, [7 => 'Pat First'], false)->providerDays[0]->items[0];

        self::assertInstanceOf(ScheduleAppointment::class, $appointment);
        self::assertNull($appointment->patient->details);
        self::assertNull($appointment->comment);
        self::assertNull($appointment->nextAppointment);
        foreach ($this->queries as [$sql]) {
            self::assertStringNotContainsString('insurance_data', $sql);
        }
    }

    public function testAUserLimitedToTheirFacilitiesSeesOnlyAppointmentsThere(): void
    {
        $this->facilityRows = [['facility_id' => '3'], ['facility_id' => '5'], ['facility_id' => '3']];
        $date = new DateTimeImmutable('2026-03-09');

        $this->loader(42)->load($date, $date, [7 => 'Pat First'], true);

        self::assertSame([42, 42], $this->queries[0][1]);
        self::assertSame(
            ['2026-03-09', '2026-03-09', ' AND e.pc_eventstatus = 1 AND e.pc_aid IN (?) AND e.pc_facility IN (?,?)', ['7', '3', '5'], 0],
            $this->eventCalls[0]
        );
    }

    public function testAUserWithNoFacilitiesOfTheirOwnIsNotLimited(): void
    {
        $date = new DateTimeImmutable('2026-03-09');

        $this->loader(42)->load($date, $date, [7 => 'Pat First'], true);

        self::assertSame(' AND e.pc_eventstatus = 1 AND e.pc_aid IN (?)', $this->eventCalls[0][2]);
    }

    public function testNoPatientsMeansNoPatientQueries(): void
    {
        $date = new DateTimeImmutable('2026-03-09');

        $dataset = $this->loader()->load($date, $date, [7 => 'Pat First'], true);

        self::assertSame(0, $dataset->appointmentCount());
        self::assertCount(1, $this->eventCalls);
        foreach ($this->queries as [$sql]) {
            self::assertStringNotContainsString('patient_data', $sql);
        }
    }

    public function testNoProvidersReadsNothing(): void
    {
        $date = new DateTimeImmutable('2026-03-09');

        self::assertSame([], $this->loader()->load($date, $date, [], true)->providerDays);
        self::assertSame([], $this->eventCalls);
    }

    public function testARangeCannotEndBeforeItStarts(): void
    {
        $this->expectException(DomainException::class);
        $this->loader()->load(new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-08'), [7 => 'Pat'], true);
    }
}
