<?php

/**
 * Isolated FlowBoardDetailChange Test
 *
 * Changing an appointment's visit type or provider from the Flow Board.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\FlowBoard;

use OpenEMR\Appointment\FlowBoard\FlowBoardChangeResult;
use OpenEMR\Appointment\FlowBoard\FlowBoardDetailChange;
use OpenEMR\Events\Appointments\AppointmentSetEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class FlowBoardDetailChangeTest extends TestCase
{
    /**
     * @param list<AppointmentSetEvent> $events filled with the events sent
     */
    private static function change(FakeFlowBoardStore $store, array &$events = []): FlowBoardDetailChange
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AppointmentSetEvent::EVENT_HANDLE, function (AppointmentSetEvent $event) use (&$events): void {
            $events[] = $event;
        });
        return new FlowBoardDetailChange($store, $dispatcher);
    }

    public function testANewVisitTypeBecomesTheTitleAndKeepsTheProvider(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame(FlowBoardChangeResult::Saved, self::change($store)->apply(768, 9, null));
        $this->assertSame([['eventId' => 768, 'categoryId' => 9, 'title' => 'Established Patient', 'providerId' => null]], $store->savedDetails);
    }

    public function testANewProviderKeepsTheVisitTypeAndTitleEvenWhenTheTypeIsNoLongerActive(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'), categories: []);

        $this->assertSame(FlowBoardChangeResult::Saved, self::change($store)->apply(768, 5, 8));
        $this->assertSame([['eventId' => 768, 'categoryId' => null, 'title' => null, 'providerId' => 8]], $store->savedDetails);
    }

    public function testChoosingTheCurrentValuesWritesNothing(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame(FlowBoardChangeResult::Saved, self::change($store)->apply(768, 5, 7));
        $this->assertSame([], $store->savedDetails);
    }

    /**
     * @return array<string, array{?int, ?int, bool, bool, FlowBoardChangeResult}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        return [
            'unknown visit type' => [99, null, false, false, FlowBoardChangeResult::UnknownCategory],
            'unknown provider' => [null, 99, false, false, FlowBoardChangeResult::UnknownProvider],
            'repeating' => [9, null, true, false, FlowBoardChangeResult::Repeating],
            'Visit List provider' => [null, 8, false, true, FlowBoardChangeResult::VisitList],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testRefusedChanges(?int $categoryId, ?int $providerId, bool $repeating, bool $visitList, FlowBoardChangeResult $expected): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', $repeating, $visitList));

        $this->assertSame($expected, self::change($store)->apply(768, $categoryId, $providerId));
        $this->assertSame([], $store->savedDetails);
    }

    public function testAnAppointmentWithSeveralProvidersIsChangedInTheDialog(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', providerGroup: true));

        $this->assertSame(FlowBoardChangeResult::ProviderGroup, self::change($store)->apply(768, null, 8));
        $this->assertSame(FlowBoardChangeResult::ProviderGroup, self::change($store)->apply(768, 9, null));
        $this->assertSame(FlowBoardChangeResult::Saved, self::change($store)->apply(768, 5, 7));
        $this->assertSame([], $store->savedDetails);
    }

    public function testAVisitListPatientCanChangeItsVisitType(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', visitList: true));

        $this->assertSame(FlowBoardChangeResult::Saved, self::change($store)->apply(768, 9, 7));
    }

    public function testAMissingAppointment(): void
    {
        $events = [];
        $this->assertSame(FlowBoardChangeResult::NotFound, self::change(new FakeFlowBoardStore(null), $events)->apply(768, 9, null));
        $this->assertSame([], $events);
    }

    public function testASaveSendsTheAppointmentEventWithTheSavedValues(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));
        $events = [];

        self::change($store, $events)->apply(768, null, 8);

        $this->assertCount(1, $events);
        $this->assertSame(768, $events[0]->eid);
        $this->assertSame(
            ['pc_eid' => 768, 'pc_pid' => 15, 'pc_catid' => 5, 'pc_aid' => 8, 'form_pid' => 15, 'form_category' => 5, 'form_provider' => 8],
            $events[0]->givenAppointmentData()
        );
    }

    public function testNoEventWhenNothingIsSaved(): void
    {
        $events = [];
        self::change(new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30')), $events)->apply(768, 5, 7);
        self::change(new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', visitList: true)), $events)->apply(768, null, 8);

        $this->assertSame([], $events);
    }

    public function testTheAppointmentIsReadInsideTheTransaction(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        self::change($store)->apply(768, 9, 8);

        $this->assertSame(0, $store->unlockedReads);
    }

    public function testAVisitTypeChangeFromABoardShowingTheOldDateIsRefused(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $result = self::change($store)->apply(768, 9, null, '2026-11-28');

        $this->assertSame(FlowBoardChangeResult::Changed, $result);
        $this->assertSame([], $store->savedDetails);
        $this->assertSame(0, $store->unlockedReads);
    }

    public function testAVisitTypeChangeOnTheDateTheBoardShowedIsSaved(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $result = self::change($store)->apply(768, 9, null, '2026-11-30');

        $this->assertSame(FlowBoardChangeResult::Saved, $result);
        $this->assertCount(1, $store->savedDetails);
    }
}
