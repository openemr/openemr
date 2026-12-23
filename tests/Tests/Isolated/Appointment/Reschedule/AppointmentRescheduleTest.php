<?php

/**
 * Isolated AppointmentReschedule Test
 *
 * Which appointments the hover box can move to another date, and how: a single appointment of
 * one patient and one provider, still on the date the calendar showed.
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
use OpenEMR\Appointment\Reschedule\AppointmentReschedule;
use OpenEMR\Appointment\Reschedule\RescheduleResult;
use OpenEMR\Appointment\Reschedule\ScheduleWarning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class AppointmentRescheduleTest extends TestCase
{
    private static function reschedule(FakeRescheduleStore $store, ?FakeScheduleCheck $schedule = null): AppointmentReschedule
    {
        return ($schedule ?? new FakeScheduleCheck())->services($store)[0];
    }

    public function testASingleAppointmentMovesToTheNewDate(): void
    {
        $store = FakeRescheduleStore::single();

        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['date 60 2026-03-09>2026-03-16'], $store->moves);
    }

    public function testACheckOnlySaysItWouldMoveAndMovesNothing(): void
    {
        $store = FakeRescheduleStore::single();
        $from = new DateTimeImmutable('2026-03-09');

        $this->assertSame(RescheduleResult::Allowed, self::reschedule($store)->move(60, $from, new DateTimeImmutable('2026-03-16'), save: false));
        $this->assertSame(RescheduleResult::Unchanged, self::reschedule($store)->move(60, $from, $from, save: false));
        $this->assertSame([], $store->moves);
    }

    public function testAVisitListPatientMovesWithItsStop(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);

        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-05-09'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['visitList 60 2026-03-09>2026-05-09'], $store->moves);
    }

    public function testAVisitListBlockMovesWithItsPatients(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);

        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['block 60 2026-03-09>2026-03-16'], $store->moves);
    }

    public function testAPastVisitListBlockIsMovedOnlyWhenTheUserIsSure(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        [$reschedule] = (new FakeScheduleCheck())->services($store, today: '2026-03-10');

        $asked = $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::PastBlockDate, $asked);
        $this->assertSame([], $store->moves);

        $sure = $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'), sure: true);

        $this->assertSame(RescheduleResult::Saved, $sure);
        $this->assertSame(['block 60 2026-03-09>2026-03-16'], $store->moves);
    }

    public function testTodaysBlockAndAPastPatientAppointmentMoveWithoutAsking(): void
    {
        $block = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        [$reschedule] = (new FakeScheduleCheck())->services($block, today: '2026-03-09');
        $this->assertSame(RescheduleResult::Saved, $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16')));

        $patient = FakeRescheduleStore::single();
        [$reschedule] = (new FakeScheduleCheck())->services($patient, today: '2026-03-10');
        $this->assertSame(RescheduleResult::Saved, $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16')));
    }

    public function testAMoveTellsTheRestOfOpenEmr(): void
    {
        $store = FakeRescheduleStore::single();
        $announced = [];
        [$reschedule] = (new FakeScheduleCheck())->services($store, $announced);

        $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertCount(1, $announced);
        $this->assertSame(60, $announced[0]->eid);
        $this->assertSame(60, $announced[0]->givenAppointmentData()['pc_eid']);
        $this->assertSame(5, $announced[0]->givenAppointmentData()['pc_catid']);
    }

    public function testAMoveTheStoreCouldNotMakeTellsNobody(): void
    {
        $store = FakeRescheduleStore::single(moveSucceeds: false);
        $announced = [];
        [$reschedule] = (new FakeScheduleCheck())->services($store, $announced);

        $reschedule->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame([], $announced);
    }

    public function testTheNewDateIsCheckedAtTheAppointmentsTimeAndProvider(): void
    {
        $store = FakeRescheduleStore::single();
        $schedule = new FakeScheduleCheck();

        self::reschedule($store, $schedule)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(['2026-03-16 09:30 7'], $schedule->asked);
    }

    public function testAVisitAlreadySeenIsNotMovedEvenAnyway(): void
    {
        $store = FakeRescheduleStore::single(seen: true, status: '@', checkedIn: true);

        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'), true);

        $this->assertSame(RescheduleResult::Seen, $result);
        $this->assertSame([], $store->moves);
    }

    /**
     * @return array<string, array{ScheduleWarning, RescheduleResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function warningProvider(): array
    {
        return [
            'a holiday' => [ScheduleWarning::Holiday, RescheduleResult::Holiday],
            'the provider not available' => [ScheduleWarning::ProviderUnavailable, RescheduleResult::ProviderUnavailable],
            'the time booked' => [ScheduleWarning::SlotTaken, RescheduleResult::SlotTaken],
        ];
    }

    #[DataProvider('warningProvider')]
    public function testAWarningStopsTheMoveUntilItIsMadeAnyway(ScheduleWarning $warning, RescheduleResult $expected): void
    {
        $store = FakeRescheduleStore::single();
        $reschedule = self::reschedule($store, new FakeScheduleCheck($warning));
        $from = new DateTimeImmutable('2026-03-09');
        $to = new DateTimeImmutable('2026-03-16');

        $this->assertSame($expected, $reschedule->move(60, $from, $to));
        $this->assertSame([], $store->moves);

        $this->assertSame(RescheduleResult::Saved, $reschedule->move(60, $from, $to, true));
        $this->assertSame(['date 60 2026-03-09>2026-03-16'], $store->moves);
    }

    /**
     * @return array<string, array{FakeRescheduleStore, string, RescheduleResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        return [
            'no such appointment' => [new FakeRescheduleStore(null), '2026-03-16', RescheduleResult::NotFound],
            'no patient' => [FakeRescheduleStore::single(patientId: 0), '2026-03-16', RescheduleResult::NotAPatientAppointment],
            'a group session' => [FakeRescheduleStore::single(groupId: 5), '2026-03-16', RescheduleResult::NotAPatientAppointment],
            'repeating' => [FakeRescheduleStore::single(repeats: true), '2026-03-16', RescheduleResult::Repeating],
            'a repeating block' => [FakeRescheduleStore::single(patientId: 0, repeats: true, isBlock: true), '2026-03-16', RescheduleResult::Repeating],
            'several providers' => [FakeRescheduleStore::single(hasCopies: true), '2026-03-16', RescheduleResult::MultipleProviders],
            'checked in' => [FakeRescheduleStore::single(seen: true, status: '@', checkedIn: true), '2026-03-16', RescheduleResult::Seen],
            'set back to none, with an encounter' => [FakeRescheduleStore::single(seen: true), '2026-03-16', RescheduleResult::HasEncounter],
            'canceled, with an encounter' => [FakeRescheduleStore::single(seen: true, status: 'x'), '2026-03-16', RescheduleResult::HasEncounter],
            'canceled, which the site counts as a check-in' => [FakeRescheduleStore::single(seen: true, status: 'x', checkedIn: true), '2026-03-16', RescheduleResult::Seen],
            'a block with a patient seen on it' => [FakeRescheduleStore::single(patientId: 0, isBlock: true, seen: true), '2026-03-16', RescheduleResult::Seen],
            'moved since the calendar showed it' => [FakeRescheduleStore::single(date: '2026-03-10'), '2026-03-16', RescheduleResult::Changed],
            'the same date' => [FakeRescheduleStore::single(), '2026-03-09', RescheduleResult::Unchanged],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testWhatTheBoxDoesNotMove(FakeRescheduleStore $store, string $to, RescheduleResult $expected): void
    {
        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable($to));

        $this->assertSame($expected, $result);
        $this->assertSame([], $store->moves);
    }

    public function testAMoveTheStoreCouldNotMakeIsAChange(): void
    {
        $store = FakeRescheduleStore::single(moveSucceeds: false);

        $result = self::reschedule($store)->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Changed, $result);
    }
}
