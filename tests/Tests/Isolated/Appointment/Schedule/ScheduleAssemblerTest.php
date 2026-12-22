<?php

/**
 * Isolated ScheduleAssembler Test
 *
 * Putting a schedule together: a day per provider and date, only patient appointments, timed
 * appointments by start time, each Visit List at its block's start after the timed appointments
 * that start then, its patients in Order #, and a Visit List patient no block claims at its own
 * time.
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
use OpenEMR\Appointment\Schedule\ScheduleAppointment;
use OpenEMR\Appointment\Schedule\ScheduleAssembler;
use OpenEMR\Appointment\Schedule\ScheduleDataset;
use OpenEMR\Appointment\Schedule\ScheduleNextAppointment;
use OpenEMR\Appointment\Schedule\SchedulePatient;
use OpenEMR\Appointment\Schedule\ScheduleVisitList;
use OpenEMR\Appointment\VisitList\VisitList;
use OpenEMR\Appointment\VisitList\VisitListBlock;
use OpenEMR\Appointment\VisitList\VisitListEntry;
use OpenEMR\Appointment\VisitList\VisitListSchedule;
use PHPUnit\Framework\TestCase;

final class ScheduleAssemblerTest extends TestCase
{
    private const DATE = '2026-03-09';
    private const PROVIDER = 7;

    /**
     * A fetchEvents() row for a patient appointment.
     *
     * @return array<string, string>
     */
    private static function appointment(int $eid, int $pid, string $time, string $date = self::DATE, int $provider = self::PROVIDER): array
    {
        return [
            'pc_eid' => (string) $eid,
            'pid' => (string) $pid,
            'uprovider_id' => (string) $provider,
            'pc_eventDate' => $date,
            'pc_startTime' => $time,
            'pc_catname' => 'Office Visit',
            'pc_apptstatus' => '-',
            'pc_hometext' => 'comment ' . $eid,
            'pc_gid' => '0',
            'pc_title' => 'Office Visit',
        ];
    }

    /**
     * A fetchEvents() row for an event with no patient, such as a Visit List block or Lunch.
     *
     * @return array<string, string>
     */
    private static function event(int $eid, string $time, string $title, string $date = self::DATE): array
    {
        return [
            'pc_eid' => (string) $eid,
            'pid' => '',
            'uprovider_id' => (string) self::PROVIDER,
            'pc_eventDate' => $date,
            'pc_startTime' => $time,
            'pc_title' => $title,
        ];
    }

    private static function patient(int $pid): SchedulePatient
    {
        return new SchedulePatient($pid, 'P' . $pid, 'Last' . $pid, 'First' . $pid, '', null);
    }

    private static function visitList(int $blockEid, string $start, string $end, VisitListEntry ...$entries): VisitList
    {
        return new VisitList(
            new VisitListBlock(
                $blockEid,
                self::PROVIDER,
                3,
                new DateTimeImmutable(self::DATE . ' ' . $start),
                new DateTimeImmutable(self::DATE . ' ' . $end)
            ),
            array_values($entries)
        );
    }

    private static function entry(int $eid, int $pid, string $start, int $sequence): VisitListEntry
    {
        return new VisitListEntry($eid, $pid, self::PROVIDER, new DateTimeImmutable(self::DATE . ' ' . $start), $sequence, null);
    }

    /**
     * @param list<array<string, string>> $events
     * @param array<int, SchedulePatient>|null $patients
     * @param array<int, ScheduleNextAppointment> $next
     */
    private static function assemble(
        array $events,
        VisitListSchedule $lists,
        ?array $patients = null,
        array $next = [],
        string $to = self::DATE,
        bool $withComments = true,
    ): ScheduleDataset {
        if ($patients === null) {
            $patients = [];
            foreach ($events as $event) {
                $pid = (int) $event['pid'];
                if ($pid > 0) {
                    $patients[$pid] = self::patient($pid);
                }
            }
        }
        return (new ScheduleAssembler())->assemble(
            new DateTimeImmutable(self::DATE),
            new DateTimeImmutable($to),
            [self::PROVIDER => 'Pat Provider'],
            $events,
            $lists,
            $patients,
            $next,
            ['-' => ['title' => 'None', 'color' => '#FFFFFF']],
            static fn(string $name): string => 'xl:' . $name,
            $withComments,
        );
    }

    /**
     * Each item of the first provider day as "time eid" for an appointment and
     * "list block-eid: eid, eid" for a Visit List.
     *
     * @return list<string>
     */
    private static function summary(ScheduleDataset $dataset, int $index = 0): array
    {
        $summary = [];
        foreach ($dataset->providerDays[$index]->items as $item) {
            if ($item instanceof ScheduleVisitList) {
                $summary[] = 'list ' . $item->eventId . ': ' . implode(', ', array_map(
                    static fn(ScheduleAppointment $appointment): string => '#' . $appointment->order . ' ' . $appointment->eventId,
                    $item->appointments
                ));
            } else {
                $summary[] = $item->start->format('H:i') . ' ' . $item->eventId;
            }
        }
        return $summary;
    }

    public function testTimedAppointmentsAreInStartOrder(): void
    {
        $dataset = self::assemble(
            [self::appointment(3, 30, '10:00:00'), self::appointment(1, 10, '08:30:00'), self::appointment(2, 20, '09:00:00')],
            VisitListSchedule::empty()
        );

        self::assertSame(['08:30 1', '09:00 2', '10:00 3'], self::summary($dataset));
        self::assertSame(3, $dataset->appointmentCount());
    }

    public function testEventsWithoutAPatientAndGroupAppointmentsAreLeftOut(): void
    {
        $group = self::appointment(4, 40, '11:00:00');
        $group['pc_gid'] = '5';
        $dataset = self::assemble(
            [self::event(9, '12:00:00', 'Lunch'), self::appointment(1, 10, '08:30:00'), $group],
            VisitListSchedule::empty()
        );

        self::assertSame(['08:30 1'], self::summary($dataset));
    }

    public function testAVisitListComesAfterTheTimedAppointmentsThatStartWithIt(): void
    {
        $dataset = self::assemble(
            [
                self::event(50, '09:00:00', 'Home visits'),
                self::appointment(11, 110, '09:00:00'),
                self::appointment(12, 120, '09:00:00'),
                self::appointment(1, 10, '09:00:00'),
                self::appointment(2, 20, '08:00:00'),
                self::appointment(3, 30, '13:00:00'),
            ],
            new VisitListSchedule(
                [self::visitList(50, '09:00', '12:00', self::entry(12, 120, '09:00', 1), self::entry(11, 110, '09:00', 2))],
                []
            )
        );

        self::assertSame(['08:00 2', '09:00 1', 'list 50: #1 12, #2 11', '13:00 3'], self::summary($dataset));
        self::assertSame(5, $dataset->appointmentCount());

        $visitList = $dataset->providerDays[0]->items[2];
        self::assertInstanceOf(ScheduleVisitList::class, $visitList);
        self::assertSame('Home visits', $visitList->title);
        self::assertSame('12:00', $visitList->end->format('H:i'));
    }

    public function testAnEmptyVisitListIsStillShown(): void
    {
        $dataset = self::assemble(
            [self::event(50, '09:00:00', 'Home visits')],
            new VisitListSchedule([self::visitList(50, '09:00', '12:00')], [])
        );

        self::assertSame(['list 50: '], self::summary($dataset));
        self::assertSame(0, $dataset->appointmentCount());
    }

    public function testAVisitListPatientNoBlockClaimsIsListedAtItsTime(): void
    {
        $dataset = self::assemble(
            [self::appointment(1, 10, '14:00:00'), self::appointment(2, 20, '08:00:00')],
            new VisitListSchedule([], [self::entry(1, 10, '14:00', 1)])
        );

        self::assertSame(['08:00 2', '14:00 1'], self::summary($dataset));
    }

    public function testEachDateAndProviderGetsADayEvenWhenEmpty(): void
    {
        $dataset = self::assemble(
            [self::appointment(1, 10, '08:00:00', '2026-03-10')],
            VisitListSchedule::empty(),
            to: '2026-03-11'
        );

        self::assertCount(3, $dataset->providerDays);
        self::assertSame([], self::summary($dataset, 0));
        self::assertSame(['08:00 1'], self::summary($dataset, 1));
        self::assertSame([], self::summary($dataset, 2));
    }

    public function testARepeatingAppointmentIsListedOnEachOfItsDates(): void
    {
        $dataset = self::assemble(
            [self::appointment(1, 10, '08:00:00'), self::appointment(1, 10, '08:00:00', '2026-03-10')],
            VisitListSchedule::empty(),
            to: '2026-03-10'
        );

        self::assertSame(['08:00 1'], self::summary($dataset, 0));
        self::assertSame(['08:00 1'], self::summary($dataset, 1));
    }

    public function testAnAppointmentWhosePatientWasNotFoundIsLeftOut(): void
    {
        $dataset = self::assemble(
            [self::appointment(1, 10, '08:00:00'), self::appointment(2, 20, '09:00:00')],
            VisitListSchedule::empty(),
            [20 => self::patient(20)]
        );

        self::assertSame(['09:00 2'], self::summary($dataset));
    }

    public function testStatusCategoryCommentAndNextAppointmentAreCarried(): void
    {
        $unknown = self::appointment(2, 20, '09:00:00');
        $unknown['pc_apptstatus'] = '@';
        $next = new ScheduleNextAppointment(new DateTimeImmutable('2026-04-01 10:00'), 'Pat Provider');
        $dataset = self::assemble([self::appointment(1, 10, '08:00:00'), $unknown], VisitListSchedule::empty(), null, [10 => $next]);

        $first = $dataset->providerDays[0]->items[0];
        self::assertInstanceOf(ScheduleAppointment::class, $first);
        self::assertSame('xl:Office Visit', $first->category);
        self::assertSame(['code' => '-', 'title' => 'None', 'color' => '#FFFFFF'], $first->status->toArray());
        self::assertSame('comment 1', $first->comment);
        self::assertSame($next, $first->nextAppointment);

        $second = $dataset->providerDays[0]->items[1];
        self::assertInstanceOf(ScheduleAppointment::class, $second);
        self::assertSame(['code' => '@', 'title' => '@', 'color' => ''], $second->status->toArray());
        self::assertNull($second->nextAppointment);
    }

    public function testAVisitListTakesOnlyItsOwnProvidersAppointments(): void
    {
        // Moved to provider 8 between the appointment read and the Visit List read.
        $dataset = self::assemble(
            [self::event(50, '09:00:00', 'Home visits'), self::appointment(2, 20, '09:00:00', provider: 8)],
            new VisitListSchedule([self::visitList(50, '09:00', '12:00', self::entry(2, 20, '09:00', 1))], []),
        );

        $list = $dataset->providerDays[0]->items[0];
        self::assertInstanceOf(ScheduleVisitList::class, $list);
        self::assertSame([], $list->appointments);
    }

    public function testCommentsAreWithheldWithoutDemographicsAccess(): void
    {
        $dataset = self::assemble(
            [self::event(50, '09:00:00', 'Home visits'), self::appointment(1, 10, '08:00:00'), self::appointment(2, 20, '09:00:00')],
            new VisitListSchedule([self::visitList(50, '09:00', '12:00', self::entry(2, 20, '09:00', 1))], []),
            withComments: false,
        );

        $timed = $dataset->providerDays[0]->items[0];
        self::assertInstanceOf(ScheduleAppointment::class, $timed);
        self::assertNull($timed->comment);
        $list = $dataset->providerDays[0]->items[1];
        self::assertInstanceOf(ScheduleVisitList::class, $list);
        self::assertNull($list->appointments[0]->comment);
    }
}
