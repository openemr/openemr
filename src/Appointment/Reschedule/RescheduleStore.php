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
}
