<?php

/**
 * Isolated AppointmentChange Test
 *
 * Changing the time, provider, facility or category of an appointment from the hover box.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use OpenEMR\Appointment\Reschedule\AppointmentChange;
use OpenEMR\Appointment\Reschedule\ChangeField;
use OpenEMR\Appointment\Reschedule\ChangeOption;
use OpenEMR\Appointment\Reschedule\RescheduleResult;
use OpenEMR\Appointment\Reschedule\ScheduleWarning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class AppointmentChangeTest extends TestCase
{
    private static function change(FakeRescheduleStore $store, ?FakeScheduleCheck $schedule = null): AppointmentChange
    {
        return ($schedule ?? new FakeScheduleCheck())->services($store)[1];
    }

    /**
     * @return array<string, array{ChangeField, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function changeProvider(): array
    {
        return [
            'time' => [ChangeField::Time, '09:30', '10:00'],
            'provider' => [ChangeField::Provider, '7', '8'],
            'facility' => [ChangeField::Facility, '3', '4'],
            'category' => [ChangeField::Category, '5', '9'],
            'status' => [ChangeField::Status, '-', '@'],
            'comment' => [ChangeField::Comment, 'Call first', 'Gate code 4411'],
            'follow-up interval' => [ChangeField::FollowupInterval, '4 wks', 'r/s 2 wks of 5 wks'],
            'a cleared follow-up interval' => [ChangeField::FollowupInterval, '4 wks', ''],
            'a follow-up interval as long as may be' => [ChangeField::FollowupInterval, '4 wks', str_repeat('é', 64)],
            'a cleared comment' => [ChangeField::Comment, 'Call first', ''],
        ];
    }

    #[DataProvider('changeProvider')]
    public function testALineChangesFromWhatTheCalendarShowed(ChangeField $field, string $expect, string $value): void
    {
        $store = FakeRescheduleStore::single();

        $result = self::change($store)->change(60, $field, $expect, $value);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame([sprintf('%s 60 %s>%s', $field->value, $expect, $value)], $store->moves);
    }

    public function testATypedCommentIsSavedAsOneTrimmedLine(): void
    {
        $store = FakeRescheduleStore::single();

        $result = self::change($store)->change(60, ChangeField::Comment, 'Call first', " Gate code\r\n 4411 ");

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['comment 60 Call first>Gate code 4411'], $store->moves);
    }

    public function testAVisitListPatientMovesToAnotherPlaceOnItsList(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);

        $result = self::change($store)->change(60, ChangeField::Order, '2', '1');

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['order 60 2>1 visitList'], $store->moves);
    }

    public function testAVisitListPatientChangesProviderOnItsList(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);

        $result = self::change($store)->change(60, ChangeField::Provider, '7', '8');

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['provider 60 7>8 visitList'], $store->moves);
    }

    public function testAVisitListPatientGetsAStopAndLosesItAgain(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);
        $this->assertSame(RescheduleResult::Saved, self::change($store)->change(60, ChangeField::Stop, '', '2'));

        $stopped = FakeRescheduleStore::single(onVisitList: true, stop: 2);
        $this->assertSame(RescheduleResult::Saved, self::change($stopped)->change(60, ChangeField::Stop, '2', ''));

        $this->assertSame(['stop 60 >2 visitList'], $store->moves);
        $this->assertSame(['stop 60 2> visitList'], $stopped->moves);
    }

    /**
     * @return array<string, array{ChangeField, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blockLineProvider(): array
    {
        return [
            'time' => [ChangeField::Time, '09:30', '10:00'],
            'provider' => [ChangeField::Provider, '7', '8'],
            'facility' => [ChangeField::Facility, '3', '4'],
        ];
    }

    #[DataProvider('blockLineProvider')]
    public function testAVisitListBlockChangesItsTimeProviderAndFacility(ChangeField $field, string $expect, string $value): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);

        $result = self::change($store)->change(60, $field, $expect, $value);

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['block ' . $field->value . ' 60 ' . $expect . '>' . $value], $store->moves);
    }

    public function testAPastBlocksProviderChangesOnlyWhenTheUserIsSureButItsTimeChangesAtOnce(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $change = (new FakeScheduleCheck())->services($store, today: '2026-03-10')[1];

        $this->assertSame(RescheduleResult::PastBlockProvider, $change->change(60, ChangeField::Provider, '7', '8'));
        $this->assertSame([], $store->moves, 'its patients would stay with provider 7: asked first');

        $this->assertSame(RescheduleResult::Saved, $change->change(60, ChangeField::Provider, '7', '8', sure: true));
        // Its patients follow a new time, so that is not asked.
        $this->assertSame(RescheduleResult::Saved, $change->change(60, ChangeField::Time, '09:30', '10:00'));
        $this->assertSame(['block provider 60 7>8', 'block time 60 09:30>10:00'], $store->moves);
    }

    public function testTodaysBlockChangesProviderWithoutAsking(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $change = (new FakeScheduleCheck())->services($store, today: '2026-03-09')[1];

        $this->assertSame(RescheduleResult::Saved, $change->change(60, ChangeField::Provider, '7', '8'));
    }

    /**
     * @return array<string, array{FakeRescheduleStore, ChangeField, string, string, RescheduleResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        return [
            'not found' => [new FakeRescheduleStore(null), ChangeField::Provider, '7', '8', RescheduleResult::NotFound],
            'no patient' => [FakeRescheduleStore::single(patientId: 0), ChangeField::Provider, '7', '8', RescheduleResult::NotAPatientAppointment],
            'a group session' => [FakeRescheduleStore::single(groupId: 5), ChangeField::Facility, '3', '4', RescheduleResult::NotAPatientAppointment],
            'repeating' => [FakeRescheduleStore::single(repeats: true), ChangeField::Category, '5', '9', RescheduleResult::Repeating],
            'several providers' => [FakeRescheduleStore::single(hasCopies: true), ChangeField::Provider, '7', '8', RescheduleResult::MultipleProviders],
            "a block's category" => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::Category, '5', '9', RescheduleResult::NotChangeable],
            "a block's status" => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::Status, '-', '@', RescheduleResult::NotChangeable],
            'a repeating block' => [FakeRescheduleStore::single(patientId: 0, repeats: true, isBlock: true), ChangeField::Time, '09:30', '10:00', RescheduleResult::Repeating],
            'a block with several providers' => [FakeRescheduleStore::single(patientId: 0, hasCopies: true, isBlock: true), ChangeField::Provider, '7', '8', RescheduleResult::MultipleProviders],
            "a Visit List patient's time" => [FakeRescheduleStore::single(onVisitList: true), ChangeField::Time, '09:30', '10:00', RescheduleResult::NotChangeable],
            'the Order # of a patient on no Visit List' => [FakeRescheduleStore::single(sequence: 2), ChangeField::Order, '2', '3', RescheduleResult::NotChangeable],
            "a block's Order #" => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::Order, '', '1', RescheduleResult::NotChangeable],
            'a place not on the list' => [FakeRescheduleStore::single(onVisitList: true, sequence: 2), ChangeField::Order, '2', '9', RescheduleResult::UnknownChoice],
            'the Stop # of a patient on no Visit List' => [FakeRescheduleStore::single(), ChangeField::Stop, '', '1', RescheduleResult::NotChangeable],
            "a block's Stop #" => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::Stop, '', '1', RescheduleResult::NotChangeable],
            "a stop past the list's length" => [FakeRescheduleStore::single(onVisitList: true), ChangeField::Stop, '', '9', RescheduleResult::UnknownChoice],
            'a Stop # changed since the calendar showed it' => [FakeRescheduleStore::single(onVisitList: true, stop: 1), ChangeField::Stop, '2', '', RescheduleResult::Changed],
            'an Order # changed since the calendar showed it' => [FakeRescheduleStore::single(onVisitList: true, sequence: 1), ChangeField::Order, '2', '3', RescheduleResult::Changed],
            'an all-day time' => [FakeRescheduleStore::single(allDay: true), ChangeField::Time, '09:30', '10:00', RescheduleResult::NotChangeable],
            'changed since the calendar showed it' => [FakeRescheduleStore::single(), ChangeField::Provider, '8', '7', RescheduleResult::Changed],
            'the same value' => [FakeRescheduleStore::single(), ChangeField::Facility, '3', '3', RescheduleResult::Unchanged],
            'a value not offered' => [FakeRescheduleStore::single(), ChangeField::Category, '5', '99', RescheduleResult::UnknownChoice],
            'a status not in use' => [FakeRescheduleStore::single(), ChangeField::Status, '-', 'x', RescheduleResult::UnknownChoice],
            'a status changed since' => [FakeRescheduleStore::single(), ChangeField::Status, '@', '-', RescheduleResult::Changed],
            'a comment changed since' => [FakeRescheduleStore::single(), ChangeField::Comment, 'Call', 'Gate', RescheduleResult::Changed],
            'the same comment, but for spaces' => [FakeRescheduleStore::single(), ChangeField::Comment, 'Call first', '  Call first ', RescheduleResult::Unchanged],
            'a comment too long' => [FakeRescheduleStore::single(), ChangeField::Comment, 'Call first', str_repeat('a', 1001), RescheduleResult::TooLong],
            'a follow-up interval changed since' => [FakeRescheduleStore::single(), ChangeField::FollowupInterval, '5 wks', '6 wks', RescheduleResult::Changed],
            'a follow-up interval too long' => [FakeRescheduleStore::single(), ChangeField::FollowupInterval, '4 wks', str_repeat('a', 65), RescheduleResult::TooLong],
            "a block's follow-up interval" => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::FollowupInterval, '4 wks', '5 wks', RescheduleResult::NotChangeable],
            'the comment of a repeating appointment' => [FakeRescheduleStore::single(repeats: true), ChangeField::Comment, 'Call first', 'x', RescheduleResult::Repeating],
            'the place of a patient on no list' => [FakeRescheduleStore::single(), ChangeField::Order, '', '1', RescheduleResult::NotChangeable],
            'the place of a block' => [FakeRescheduleStore::single(patientId: 0, isBlock: true), ChangeField::Order, '', '1', RescheduleResult::NotChangeable],
            'a place changed since' => [FakeRescheduleStore::single(onVisitList: true, sequence: 2), ChangeField::Order, '3', '1', RescheduleResult::Changed],
            'a place past the end of the list' => [FakeRescheduleStore::single(onVisitList: true, sequence: 2), ChangeField::Order, '2', '4', RescheduleResult::UnknownChoice],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testWhatTheBoxDoesNotChange(
        FakeRescheduleStore $store,
        ChangeField $field,
        string $expect,
        string $value,
        RescheduleResult $expected
    ): void {
        $this->assertSame($expected, self::change($store)->change(60, $field, $expect, $value));
        $this->assertSame([], $store->moves);
    }

    public function testAChangeTellsTheRestOfOpenEmr(): void
    {
        $store = FakeRescheduleStore::single();
        $announced = [];
        [, $change] = (new FakeScheduleCheck())->services($store, $announced);

        $change->change(60, ChangeField::Facility, '3', '4');

        $this->assertCount(1, $announced);
        $this->assertSame(60, $announced[0]->eid);
    }

    /**
     * @return array<string, array{ChangeField, string, string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function checkedLineProvider(): array
    {
        return [
            'the time, at the new time' => [ChangeField::Time, '09:30', '10:00', ['2026-03-09 10:00 7']],
            'the provider, for the new provider' => [ChangeField::Provider, '7', '8', ['2026-03-09 09:30 8']],
            'the facility, not checked' => [ChangeField::Facility, '3', '4', []],
            'the status, not checked' => [ChangeField::Status, '-', '@', []],
        ];
    }

    /**
     * @param list<string> $asked
     */
    #[DataProvider('checkedLineProvider')]
    public function testATimeOrProviderIsCheckedAgainstTheSchedule(ChangeField $field, string $expect, string $value, array $asked): void
    {
        $schedule = new FakeScheduleCheck();

        self::change(FakeRescheduleStore::single(), $schedule)->change(60, $field, $expect, $value);

        $this->assertSame($asked, $schedule->asked);
    }

    public function testAProviderNotAvailableStopsTheChangeUntilItIsMadeAnyway(): void
    {
        $store = FakeRescheduleStore::single();
        $change = self::change($store, new FakeScheduleCheck(ScheduleWarning::ProviderUnavailable));

        $this->assertSame(RescheduleResult::ProviderUnavailable, $change->change(60, ChangeField::Time, '09:30', '10:00'));
        $this->assertSame([], $store->moves);

        $this->assertSame(RescheduleResult::Saved, $change->change(60, ChangeField::Time, '09:30', '10:00', true));
        $this->assertSame(['time 60 09:30>10:00'], $store->moves);
    }

    public function testAChangeTheStoreCouldNotMakeIsAChange(): void
    {
        $store = FakeRescheduleStore::single(moveSucceeds: false);

        $result = self::change($store)->change(60, ChangeField::Facility, '3', '4');

        $this->assertSame(RescheduleResult::Changed, $result);
    }

    public function testTheOptionsComeWithTheCurrentValue(): void
    {
        $options = self::change(FakeRescheduleStore::single())->options(60, ChangeField::Provider);

        $this->assertNull($options->refusal);
        $this->assertSame('7', $options->current);
        $this->assertSame(['7', '8'], array_map(static fn(ChangeOption $option): string => $option->value, $options->options));
    }

    public function testNoOptionsForALineThatCannotChange(): void
    {
        $options = self::change(FakeRescheduleStore::single(onVisitList: true))->options(60, ChangeField::Time);

        $this->assertSame(RescheduleResult::NotChangeable, $options->refusal);
        $this->assertSame([], $options->options);
    }

    public function testALineChangesOnTheDateTheCalendarShowed(): void
    {
        $store = FakeRescheduleStore::single();

        $result = self::change($store)->change(60, ChangeField::Status, '-', '@', shownDate: '2026-03-09');

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['status 60 ->@'], $store->moves);
    }

    public function testALineIsNotChangedOnAnAppointmentMovedToAnotherDateSinceTheCalendarShowedIt(): void
    {
        // Shown on 2026-03-02, moved to 2026-03-09 since: the status the stale box sets
        // would land on the new date.
        $store = FakeRescheduleStore::single();

        $result = self::change($store)->change(60, ChangeField::Status, '-', '@', shownDate: '2026-03-02');

        $this->assertSame(RescheduleResult::Changed, $result);
        $this->assertSame([], $store->moves);
    }

    public function testAVisitListPatientMovedWithItsListIsNotChangedFromTheOldDate(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);

        $result = self::change($store)->change(60, ChangeField::Comment, 'Call first', 'Gate code 4411', shownDate: '2026-03-02');

        $this->assertSame(RescheduleResult::Changed, $result);
        $this->assertSame([], $store->moves);
    }

    public function testAVisitListBlockMovedToAnotherDateIsNotChangedFromTheOldDate(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);

        $result = self::change($store)->change(60, ChangeField::Facility, '3', '4', shownDate: '2026-03-02');

        $this->assertSame(RescheduleResult::Changed, $result);
        $this->assertSame([], $store->moves);
    }
}
