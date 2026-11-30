<?php

/**
 * FlowBoardStore
 *
 * What a Flow Board change reads and writes: the appointment, the status and room lists, the
 * patient tracker and the arrival encounter, and the visit types and providers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

interface FlowBoardStore
{
    /**
     * The appointment, read and locked until the transaction ends; called inside atomically().
     */
    public function appointment(int $eventId): ?FlowBoardAppointment;

    /**
     * The active options of a list (apptstat, patient_flow_board_rooms) in list order, with
     * their untranslated titles.
     *
     * @return list<array{id: string, title: string}>
     */
    public function activeOptions(string $listId): array;

    /**
     * The active visit types (patient appointment categories) by name, with their untranslated
     * names.
     *
     * @return list<array{id: int, title: string}>
     */
    public function categories(): array;

    /**
     * The active providers by name, "Last, First".
     *
     * @return list<array{id: int, title: string}>
     */
    public function providers(): array;

    /**
     * Records on the appointment (read locked by appointment()) each of the visit type, title
     * and provider that is not null; the others are left as they are. A new provider also goes
     * on the arrival encounter, when the appointment's tracker has one that still has the old
     * provider and nothing on it is billed yet.
     */
    public function saveDetails(FlowBoardAppointment $appointment, ?int $categoryId, ?string $title, ?int $providerId): void;

    public function isCheckIn(string $status): bool;

    /**
     * The encounter on the appointment's tracker, or 0 when it has no tracker or no encounter.
     */
    public function trackerEncounter(FlowBoardAppointment $appointment): int;

    /**
     * Creates the arrival encounter, as the status popup does; 0 when none was created.
     */
    public function createArrivalEncounter(FlowBoardAppointment $appointment): int;

    /**
     * Runs the action in one database transaction: everything it writes is committed together,
     * or rolled back together when it throws (and the exception is rethrown).
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function atomically(callable $action): mixed;

    /**
     * Records the status and room on the tracker (creating it when needed) and on the
     * appointment, with the encounter when it is not 0. False when the tracker refused the save.
     */
    public function save(FlowBoardAppointment $appointment, string $user, string $status, string $room, int $encounter): bool;
}
