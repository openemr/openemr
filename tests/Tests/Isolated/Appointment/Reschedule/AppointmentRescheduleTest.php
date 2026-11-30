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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class AppointmentRescheduleTest extends TestCase
{
    public function testASingleAppointmentMovesToTheNewDate(): void
    {
        $store = FakeRescheduleStore::single();

        $result = (new AppointmentReschedule($store))->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['date 60 2026-03-09>2026-03-16'], $store->moves);
    }

    public function testAVisitListPatientMovesWithItsStop(): void
    {
        $store = FakeRescheduleStore::single(onVisitList: true);

        $result = (new AppointmentReschedule($store))->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-05-09'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['visitList 60 2026-03-09>2026-05-09'], $store->moves);
    }

    public function testAVisitListBlockMovesWithItsPatients(): void
    {
        $store = FakeRescheduleStore::single(patientId: 0, isBlock: true);

        $result = (new AppointmentReschedule($store))->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Saved, $result);
        $this->assertSame(['block 60 2026-03-09>2026-03-16'], $store->moves);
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
            'moved since the calendar showed it' => [FakeRescheduleStore::single(date: '2026-03-10'), '2026-03-16', RescheduleResult::Changed],
            'the same date' => [FakeRescheduleStore::single(), '2026-03-09', RescheduleResult::Unchanged],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testWhatTheBoxDoesNotMove(FakeRescheduleStore $store, string $to, RescheduleResult $expected): void
    {
        $result = (new AppointmentReschedule($store))->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable($to));

        $this->assertSame($expected, $result);
        $this->assertSame([], $store->moves);
    }

    public function testAMoveTheStoreCouldNotMakeIsAChange(): void
    {
        $store = FakeRescheduleStore::single(moveSucceeds: false);

        $result = (new AppointmentReschedule($store))->move(60, new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-16'));

        $this->assertSame(RescheduleResult::Changed, $result);
    }
}
