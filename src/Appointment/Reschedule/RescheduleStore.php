<?php

/**
 * RescheduleStore
 *
 * Where AppointmentReschedule and AppointmentChange read an appointment and write its new date
 * or line.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use DateTimeImmutable;

interface RescheduleStore
{
    /**
     * The place on a Visit List after its last patient, whoever is on it when the move is
     * saved: a position past any list's end (placeOnList() puts it last).
     */
    public const LAST_PLACE = PHP_INT_MAX;

    public function find(int $eventId): ?RescheduleAppointment;

    // Each write takes the appointment as find() gave it and the caller checked it, and changes
    // nothing when its date, start time, length, provider or category has changed since: the
    // schedule check and the rules were answered for those.

    /**
     * Move a single, non-repeating appointment from one date to another, keeping its time,
     * provider and everything else. False when it had changed, had become
     * repeating, or had joined a Visit List, so nothing changed.
     */
    public function moveDate(RescheduleAppointment $appointment, DateTimeImmutable $to): bool;

    /**
     * Move a Visit List patient to another date: it joins the list of its provider's Visit
     * List block on the new date (last, at the block's start), keeping the Stop # it has at the
     * time of the move, and the list it left closes the gap. With no block that day it keeps its
     * time, on no list. False when it had changed, had become repeating, or had left
     * the Visit List, so nothing changed.
     */
    public function moveVisitListPatient(RescheduleAppointment $appointment, DateTimeImmutable $to): bool;

    /**
     * Change one line of a single, non-repeating appointment from $expect to $value. A Visit
     * List patient given another provider joins that provider's list that day, keeping its
     * Stop #. A new status is recorded for the Flow Board, as the Flow Board records it. False
     * when the line no longer had $expect, or the appointment had become
     * repeating or joined or left a Visit List, so nothing changed.
     */
    public function change(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool;

    /**
     * Move a single, non-repeating Visit List block to another date, and its patients with it
     * as the appointment dialog moves them (VisitListService::moveWithBlock). False when it had
     * changed, had become repeating, or a patient on it had been seen, so nothing changed.
     */
    public function moveBlock(RescheduleAppointment $appointment, DateTimeImmutable $to): bool;

    /**
     * Change the start time, provider or facility of a single, non-repeating Visit List block
     * from $expect to $value. A new time or provider takes its patients with it, as a move of
     * the block does. False when the line no longer had $expect, or the block had become
     * repeating, so nothing changed.
     */
    public function changeBlock(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool;

    // A drag on the day and week grids (AppointmentMove) changes the date, start time and
    // provider at once. Each of these writes them together, in one transaction with whatever
    // the Visit Lists need, and starts the appointment again with no status when the date
    // changes, as a move to another date does.

    /**
     * Move a single, non-repeating appointment that is on no Visit List to $to, keeping its
     * length. False when it had changed, had become repeating, had joined a Visit List, or (for
     * another date) had been seen, so nothing changed.
     */
    public function moveTimed(RescheduleAppointment $appointment, CalendarSlot $to): bool;

    /**
     * Put a single, non-repeating appointment on the Visit List of $to's provider whose block
     * starts at $to (a patient on a list already may be put on another, or at another place on
     * its own), at Order # $position (last when past the end, as LAST_PLACE always is), the
     * others moved down to make room. A patient on a list
     * keeps its Stop #; the list it left closes the gap. False as for moveTimed().
     */
    public function placeOnList(RescheduleAppointment $appointment, CalendarSlot $to, int $position): bool;

    /**
     * Take a Visit List patient off its list to $to on the grid, $duration seconds long (it had
     * none on the list); the list closes the gap. False when it had changed, had left the list,
     * or (for another date) had been seen, so nothing changed.
     */
    public function takeOffList(RescheduleAppointment $appointment, CalendarSlot $to, int $duration): bool;

    /**
     * Move a single, non-repeating Visit List block to $to, its patients with it, as
     * moveBlock() and changeBlock() do. False when it had changed, had become repeating, or (for
     * another date) a patient on it had been seen, so nothing changed.
     */
    public function moveBlockTo(RescheduleAppointment $appointment, CalendarSlot $to): bool;

    /**
     * The start time (H:i) of the provider's Visit List block whose list a patient starting at
     * $start would be on, or null when there is none.
     */
    public function listStart(int $providerId, DateTimeImmutable $start): ?string;

    /**
     * The length, in seconds, an appointment of this category gets (its pc_duration), or 0.
     */
    public function defaultDuration(int $categoryId): int;
}
