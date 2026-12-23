<?php

/**
 * Isolated AppointmentMove Test
 *
 * What a drag on the calendar's day or week grid moves, and how: a single appointment of one
 * patient and one provider, or a single Visit List block, to another time, day or provider, onto
 * a Visit List or off one.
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
use OpenEMR\Appointment\Reschedule\AppointmentMove;
use OpenEMR\Appointment\Reschedule\CalendarSlot;
use OpenEMR\Appointment\Reschedule\RescheduleResult;
use OpenEMR\Appointment\Reschedule\ScheduleWarning;
use OpenEMR\Events\Appointments\AppointmentSetEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class AppointmentMoveTest extends TestCase
{
    /**
     * @param list<AppointmentSetEvent> $announced
     */
    private static function move(FakeRescheduleStore $store, ?FakeScheduleCheck $schedule = null, array &$announced = []): AppointmentMove
    {
        return ($schedule ?? new FakeScheduleCheck())->services($store, $announced)[2];
    }

    private static function slot(string $date, string $time, int $provider = 7, ?int $duration = null): CalendarSlot
    {
        return new CalendarSlot(new DateTimeImmutable($date), $time, $provider, $duration);
    }

    /** Where the fake store's appointment is shown: 2026-03-09 09:30 with provider 7. */
    private static function shown(): CalendarSlot
    {
        return self::slot('2026-03-09', '09:30');
    }

    /** Where the fake store's appointment is shown when it is on a Visit List (no time). */
    private static function shownOnList(): CalendarSlot
    {
        return self::slot('2026-03-09', '');
    }

    public function testAnAppointmentMovesToAnotherTimeDayAndProvider(): void
    {
        $store = FakeRescheduleStore::single();
        $schedule = new FakeScheduleCheck();
        $announced = [];

        $result = self::move($store, $schedule, $announced)->move(60, self::shown(), self::slot('2026-03-10', '11:15', 8), null);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['timed 60 2026-03-09 09:30 7>2026-03-10 11:15 8'], $store->moves);
        $this->assertSame(['2026-03-10 11:15 8'], $schedule->asked);
        $this->assertCount(1, $announced);
    }

    public function testAnAppointmentDroppedOnAVisitListJoinsItAtThatPlace(): void
    {
        $store = FakeRescheduleStore::single();
        $store->listStarts['8 2026-03-10 08:00'] = '08:00';

        $result = self::move($store)->move(60, self::shown(), self::slot('2026-03-10', '08:00', 8), 2);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-10 08:00 8 #2'], $store->moves);
    }

    public function testAVisitListPatientMovesToAnotherPlaceOnItsList(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 4);
        $store->listStarts['7 2026-03-09 09:30'] = '09:30';

        $result = self::move($store)->move(60, self::shownOnList(), self::slot('2026-03-09', '09:30'), 1);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 09:30 7 #1'], $store->moves);
    }

    public function testAVisitListPatientDraggedToTheGridGetsItsCategorysLength(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);

        $result = self::move($store)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00'), null);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 14:00 7 1800s'], $store->moves);
    }

    public function testAVisitListPatientGivenALengthGetsThatLength(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);

        $result = self::move($store)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00', duration: 3600), null);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 14:00 7 3600s'], $store->moves);
    }

    public function testALengthIsNotUsedForATimedAppointment(): void
    {
        $store = FakeRescheduleStore::single();

        self::move($store)->move(60, self::slot('2026-03-09', '09:30'), self::slot('2026-03-09', '14:00', duration: 3600), null);

        $this->assertSame(['timed 60 2026-03-09 09:30 7>2026-03-09 14:00 7'], $store->moves);
    }

    public function testADragIsRefusedWhenTheAppointmentNoLongerHasTheLengthItShowed(): void
    {
        $store = FakeRescheduleStore::single();

        $changed = self::move($store)->move(60, self::slot('2026-03-09', '09:30', duration: 1800), self::slot('2026-03-09', '14:00'), null);
        $this->assertSame(RescheduleResult::Changed, $changed);
        $this->assertSame([], $store->moves);

        $saved = self::move($store)->move(60, self::slot('2026-03-09', '09:30', duration: 900), self::slot('2026-03-09', '14:00'), null);
        $this->assertSame(RescheduleResult::Saved, $saved);
    }

    public function testAMoveWhoseEndCannotBeStoredIsRefusedBeforeTheScheduleIsAsked(): void
    {
        // The length a patient taken off its list is given, its category's, and a timed
        // appointment's own, each ending a second past 838:59:59. Even anyway doesn't pass it.
        $given = FakeRescheduleStore::single(onVisitList: true, sequence: 2);
        $category = FakeRescheduleStore::single(onVisitList: true, sequence: 2);
        $category->categoryDuration = 2970000;
        $timed = FakeRescheduleStore::single(duration: 2970000);
        $schedule = new FakeScheduleCheck(ScheduleWarning::SlotTaken);

        $this->assertSame(RescheduleResult::NotChangeable, self::move($given, $schedule)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00', duration: 2970000), null));
        $this->assertSame(RescheduleResult::NotChangeable, self::move($category, $schedule)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00'), null));
        $this->assertSame(RescheduleResult::NotChangeable, self::move($timed, $schedule)->move(60, self::shown(), self::slot('2026-03-09', '14:00'), null));
        $this->assertSame(RescheduleResult::NotChangeable, self::move($timed, $schedule)->move(60, self::shown(), self::slot('2026-03-09', '14:00'), null, true));
        $this->assertSame([], [...$given->moves, ...$category->moves, ...$timed->moves]);
        $this->assertSame([], $schedule->asked);
    }

    public function testALongAppointmentIsStillPutOnAListWhereItHasNoLength(): void
    {
        $store = FakeRescheduleStore::single(duration: 2970000);
        $store->listStarts['7 2026-03-09 14:00'] = '14:00';

        $this->assertSame(RescheduleResult::Saved, self::move($store)->move(60, self::shown(), self::slot('2026-03-09', '14:00'), 1));
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 14:00 7 #1'], $store->moves);
    }

    public function testACategoryWithNoLengthGivesFifteenMinutes(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);
        $store->categoryDuration = 0;

        self::move($store)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00'), null);

        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 14:00 7 900s'], $store->moves);
    }

    public function testAnUnnumberedVisitListPatientDroppedOnTheGridAtItsBlocksStartLeavesTheList(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);

        $result = self::move($store)->move(60, self::shownOnList(), self::slot('2026-03-09', '09:30'), null);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 09:30 7 1800s'], $store->moves);
    }

    public function testABlockMovesWithItsPatients(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);

        $result = self::move($store)->move(60, self::shown(), self::slot('2026-03-11', '13:00', 8), null);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['blockTo 60 2026-03-09 09:30 7>2026-03-11 13:00 8'], $store->moves);
    }

    public function testAPastBlockDraggedToAnotherDateOrProviderAsksFirst(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $move = (new FakeScheduleCheck())->services($store, today: '2026-03-10')[2];

        $this->assertSame(RescheduleResult::PastBlockDate, $move->move(60, self::shown(), self::slot('2026-03-11', '13:00', 8), null));
        $this->assertSame(RescheduleResult::PastBlockProvider, $move->move(60, self::shown(), self::slot('2026-03-09', '13:00', 8), null));
        // A check before a drop asks the same question.
        $this->assertSame(RescheduleResult::PastBlockProvider, $move->move(60, self::shown(), self::slot('2026-03-09', '13:00', 8), null, save: false));
        $this->assertSame([], $store->moves);

        $this->assertSame(RescheduleResult::Saved, $move->move(60, self::shown(), self::slot('2026-03-09', '13:00', 8), null, sure: true));
        // Its patients follow a new time on its date, so that is not asked.
        $this->assertSame(RescheduleResult::Saved, $move->move(60, self::shown(), self::slot('2026-03-09', '11:00'), null));
        $this->assertSame(
            ['blockTo 60 2026-03-09 09:30 7>2026-03-09 13:00 8', 'blockTo 60 2026-03-09 09:30 7>2026-03-09 11:00 7'],
            $store->moves
        );
    }

    public function testADropOnAListThatIsNotThereIsRefused(): void
    {
        $store = FakeRescheduleStore::single();
        $store->listStarts['7 2026-03-09 13:00'] = '12:00';

        $this->assertSame(RescheduleResult::NoList, self::move($store)->move(60, self::shown(), self::slot('2026-03-09', '13:00'), 1));
        $this->assertSame(RescheduleResult::NoList, self::move($store)->move(60, self::shown(), self::slot('2026-03-09', '15:00'), 1));
        $this->assertSame([], $store->moves);
    }

    public function testTheScheduleIsCheckedForTheAppointmentAsItWillBe(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);
        $schedule = new FakeScheduleCheck(ScheduleWarning::SlotTaken);

        $result = self::move($store, $schedule)->move(60, self::shownOnList(), self::slot('2026-03-09', '14:00'), null);

        $this->assertSame(RescheduleResult::SlotTaken, $result);
        $this->assertSame([], $store->moves);
        $this->assertSame(['2026-03-09 14:00 7'], $schedule->asked);
    }

    public function testAnywaySavesDespiteAWarning(): void
    {
        $store = FakeRescheduleStore::single();
        $schedule = new FakeScheduleCheck(ScheduleWarning::Holiday);

        $result = self::move($store, $schedule)->move(60, self::shown(), self::slot('2026-03-10', '09:30'), null, true);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame([], $schedule->asked);
    }

    public function testAnywayDoesNotReachAProviderTheBoxDoesNotOffer(): void
    {
        $store = FakeRescheduleStore::single();

        $result = self::move($store)->move(60, self::shown(), self::slot('2026-03-09', '10:00', 9), null, true);

        $this->assertSame(RescheduleResult::UnknownChoice, $result);
        $this->assertSame([], $store->moves);
    }

    public function testACheckOnlyAnswersAsASaveWouldAndMovesNothing(): void
    {
        $store = FakeRescheduleStore::single();
        $announced = [];

        $allowed = self::move($store, null, $announced)->move(60, self::shown(), self::slot('2026-03-10', '11:15', 8), null, save: false);
        $warned = self::move($store, new FakeScheduleCheck(ScheduleWarning::SlotTaken))->move(60, self::shown(), self::slot('2026-03-10', '11:15', 8), null, save: false);
        $refused = self::move($store)->move(60, self::shown(), self::slot('2026-03-10', '11:15', 9), null, save: false);

        $this->assertSame(RescheduleResult::Allowed, $allowed);
        $this->assertSame(RescheduleResult::SlotTaken, $warned);
        $this->assertSame(RescheduleResult::UnknownChoice, $refused);
        $this->assertSame([], $store->moves);
        $this->assertSame([], $announced);
    }

    public function testAStoreThatChangesNothingIsAConflict(): void
    {
        $store = FakeRescheduleStore::single(moveSucceeds: false);
        $announced = [];

        $result = self::move($store, null, $announced)->move(60, self::shown(), self::slot('2026-03-09', '10:00'), null);

        $this->assertSame(RescheduleResult::Changed, $result);
        $this->assertSame([], $announced);
    }

    public function testASeenVisitMovesOnlyOnItsDate(): void
    {
        $store = FakeRescheduleStore::single(seen: true, status: '@', checkedIn: true);

        $this->assertSame(RescheduleResult::Seen, self::move($store)->move(60, self::shown(), self::slot('2026-03-10', '09:30'), null));
        $this->assertSame(RescheduleResult::Saved, self::move($store)->move(60, self::shown(), self::slot('2026-03-09', '10:30', 8), null));
    }

    public function testAnAppointmentSetBackToNoneIsHeldByItsEncounter(): void
    {
        $store = FakeRescheduleStore::single(seen: true);

        $this->assertSame(RescheduleResult::HasEncounter, self::move($store)->move(60, self::shown(), self::slot('2026-03-10', '09:30'), null));
        $this->assertSame([], $store->moves);
    }

    /**
     * @return array<string, array{FakeRescheduleStore, CalendarSlot, CalendarSlot, ?int, RescheduleResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        $shown = self::shown();
        $later = self::slot('2026-03-09', '10:00');
        return [
            'no appointment' => [new FakeRescheduleStore(null), $shown, $later, null, RescheduleResult::NotFound],
            'no patient' => [FakeRescheduleStore::single(patientId: 0), $shown, $later, null, RescheduleResult::NotAPatientAppointment],
            'a group' => [FakeRescheduleStore::single(groupId: 3), $shown, $later, null, RescheduleResult::NotAPatientAppointment],
            'repeating' => [FakeRescheduleStore::single(repeats: true), $shown, $later, null, RescheduleResult::Repeating],
            'several providers' => [FakeRescheduleStore::single(hasCopies: true), $shown, $later, null, RescheduleResult::MultipleProviders],
            'moved to another date since' => [FakeRescheduleStore::single(), self::slot('2026-03-02', '09:30'), $later, null, RescheduleResult::Changed],
            'moved to another time since' => [FakeRescheduleStore::single(), self::slot('2026-03-09', '09:00'), $later, null, RescheduleResult::Changed],
            'given another provider since' => [FakeRescheduleStore::single(), self::slot('2026-03-09', '09:30', 8), $later, null, RescheduleResult::Changed],
            'put on a list since' => [FakeRescheduleStore::single(onVisitList: true), $shown, $later, null, RescheduleResult::Changed],
            'all day' => [FakeRescheduleStore::single(allDay: true), self::slot('2026-03-09', ''), $later, null, RescheduleResult::NotChangeable],
            'no time to drop on' => [FakeRescheduleStore::single(), $shown, self::slot('2026-03-10', ''), null, RescheduleResult::NotChangeable],
            'a provider not offered' => [FakeRescheduleStore::single(), $shown, self::slot('2026-03-09', '10:00', 9), null, RescheduleResult::UnknownChoice],
            'a block on a list' => [FakeRescheduleStore::single(patientId: 0, isBlock: true), $shown, $later, 1, RescheduleResult::NotChangeable],
            'the same slot' => [FakeRescheduleStore::single(), $shown, $shown, null, RescheduleResult::Unchanged],
            'the same place on its list' => [FakeRescheduleStore::single(onVisitList: true, sequence: 3), self::shownOnList(), $shown, 3, RescheduleResult::Unchanged],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testARefusedMove(FakeRescheduleStore $store, CalendarSlot $from, CalendarSlot $to, ?int $position, RescheduleResult $expected): void
    {
        $this->assertSame($expected, self::move($store)->move(60, $from, $to, $position));
        $this->assertSame([], $store->moves);
    }
}
