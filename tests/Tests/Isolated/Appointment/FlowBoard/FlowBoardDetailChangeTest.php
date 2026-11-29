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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FlowBoardDetailChangeTest extends TestCase
{
    public function testANewVisitTypeBecomesTheTitleAndKeepsTheProvider(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame(FlowBoardChangeResult::Saved, (new FlowBoardDetailChange($store))->apply(768, 9, null));
        $this->assertSame([['eventId' => 768, 'categoryId' => 9, 'title' => 'Established Patient', 'providerId' => null]], $store->savedDetails);
    }

    public function testANewProviderKeepsTheVisitTypeAndTitleEvenWhenTheTypeIsNoLongerActive(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'), categories: []);

        $this->assertSame(FlowBoardChangeResult::Saved, (new FlowBoardDetailChange($store))->apply(768, 5, 8));
        $this->assertSame([['eventId' => 768, 'categoryId' => null, 'title' => null, 'providerId' => 8]], $store->savedDetails);
    }

    public function testChoosingTheCurrentValuesWritesNothing(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame(FlowBoardChangeResult::Saved, (new FlowBoardDetailChange($store))->apply(768, 5, 7));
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

        $this->assertSame($expected, (new FlowBoardDetailChange($store))->apply(768, $categoryId, $providerId));
        $this->assertSame([], $store->savedDetails);
    }

    public function testOneOfSeveralProvidersIsChangedInTheDialog(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', providerGroup: true));

        $this->assertSame(FlowBoardChangeResult::ProviderGroup, (new FlowBoardDetailChange($store))->apply(768, null, 8));
        $this->assertSame(FlowBoardChangeResult::Saved, (new FlowBoardDetailChange($store))->apply(768, 9, null));
        $this->assertSame([['eventId' => 768, 'categoryId' => 9, 'title' => 'Established Patient', 'providerId' => null]], $store->savedDetails);
    }

    public function testAVisitListPatientCanChangeItsVisitType(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', visitList: true));

        $this->assertSame(FlowBoardChangeResult::Saved, (new FlowBoardDetailChange($store))->apply(768, 9, 7));
    }

    public function testAMissingAppointmentOrARefusedSave(): void
    {
        $this->assertSame(FlowBoardChangeResult::NotFound, (new FlowBoardDetailChange(new FakeFlowBoardStore(null)))->apply(768, 9, null));

        $refusing = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'), refuseSave: true);
        $this->assertSame(FlowBoardChangeResult::Repeating, (new FlowBoardDetailChange($refusing))->apply(768, 9, null));
        $this->assertSame([], $refusing->savedDetails);
    }
}
