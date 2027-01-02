<?php

/**
 * Changes an appointment's status or room from the Flow Board, the way the old status popup
 * did: through the patient tracker, which keeps the time columns and the appointment in step,
 * creating the arrival encounter when the new status is a check-in today and the tracker has
 * no encounter yet. The appointment is read locked inside the transaction, so a reschedule
 * made meanwhile can't leave the tracker and the encounter on the old date.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use Psr\Clock\ClockInterface;

final readonly class FlowBoardChange
{
    public const STATUS_LIST = 'apptstat';
    public const ROOM_LIST = 'patient_flow_board_rooms';

    /**
     * @param bool $autoCreateEncounters the auto_create_new_encounters setting is on
     */
    public function __construct(
        private FlowBoardStore $store,
        private bool $autoCreateEncounters,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param ?string $status the new status, or null to keep it
     * @param ?string $room   the new room ('' for none), or null to keep it
     */
    /**
     * @param ?string $shownDate the date (Y-m-d) the board showed the appointment on, or null
     *                           when the board didn't say; an appointment since moved to
     *                           another date is not changed
     */
    public function apply(int $eventId, ?string $status, ?string $room, string $user, ?string $shownDate = null): FlowBoardChangeResult
    {
        try {
            return $this->store->atomically(fn(): FlowBoardChangeResult => $this->change($eventId, $status, $room, $user, $shownDate));
        } catch (FlowBoardSaveRefused) {
            // Thrown only so the transaction rolls back the arrival encounter made for the
            // refused save; the transaction rolls back only when an exception leaves it.
            return FlowBoardChangeResult::Refused;
        }
    }

    /**
     * The change itself, inside the transaction.
     */
    private function change(int $eventId, ?string $status, ?string $room, string $user, ?string $shownDate): FlowBoardChangeResult
    {
        $appointment = $this->store->appointment($eventId);
        if ($appointment === null) {
            return FlowBoardChangeResult::NotFound;
        }
        if ($appointment->repeating) {
            return FlowBoardChangeResult::Repeating;
        }
        if ($shownDate !== null && $appointment->date !== $shownDate) {
            return FlowBoardChangeResult::Changed;
        }

        // An unchanged value is kept even when its list entry is no longer active.
        $status ??= $appointment->status;
        if ($status !== $appointment->status && !$this->isActive(self::STATUS_LIST, $status)) {
            return FlowBoardChangeResult::UnknownStatus;
        }
        $room ??= $appointment->room;
        if ($room !== '' && $room !== $appointment->room && !$this->isActive(self::ROOM_LIST, $room)) {
            return FlowBoardChangeResult::UnknownRoom;
        }

        $encounter = $this->store->trackerEncounter($appointment);
        if (
            $encounter === 0
            && $this->autoCreateEncounters
            // The clock's own time zone; the calendar's clock is in the system time zone.
            && $appointment->date === $this->clock->now()->format('Y-m-d')
            && $this->store->isCheckIn($status)
        ) {
            $encounter = $this->store->createArrivalEncounter($appointment);
        }
        if (!$this->store->save($appointment, $user, $status, $room, $encounter)) {
            throw new FlowBoardSaveRefused('The tracker refused the save');
        }
        return FlowBoardChangeResult::Saved;
    }

    private function isActive(string $listId, string $optionId): bool
    {
        return in_array($optionId, array_column($this->store->activeOptions($listId), 'id'), true);
    }
}
