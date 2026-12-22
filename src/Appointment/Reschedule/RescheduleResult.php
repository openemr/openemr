<?php

/**
 * What came of a request to move an appointment to another date or change a line of it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

enum RescheduleResult
{
    /** The appointment is on the new date, or has the new value. */
    case Saved;

    /** No such appointment. */
    case NotFound;

    /** Not a patient appointment (no patient, or a group session). */
    case NotAPatientAppointment;

    /** A repeating appointment: the dialog asks which dates to change. */
    case Repeating;

    /** An appointment with several providers (copies sharing pc_multiple): the dialog moves them together. */
    case MultipleProviders;

    /** The appointment no longer has the date or value the calendar showed: someone else changed it. */
    case Changed;

    /** The new date or value is the one it has. */
    case Unchanged;

    /** This line can't be changed here: the time of a Visit List patient or an all-day appointment. */
    case NotChangeable;

    /** A value the box doesn't offer (an inactive provider, say). */
    case UnknownChoice;

    /** A typed value longer than the box allows (AppointmentChange::MAX_COMMENT). */
    case TooLong;

    /** The new date is a holiday or closed date (ScheduleWarning): saved only when asked again anyway. */
    case Holiday;

    /** The provider isn't in the office then (ScheduleWarning): saved only when asked again anyway. */
    case ProviderUnavailable;

    /** The time is booked already (ScheduleWarning): saved only when asked again anyway. */
    case SlotTaken;

    /** Checked in or out on its date, or a block with a patient seen on it: the dialog moves it. */
    case Seen;

    /** Its check-in was taken back, but it has an encounter on its date: the dialog moves it. */
    case HasEncounter;

    /**
     * A Visit List block on a date that has passed, moved to another date: its patients stay
     * on the old date (they are history), so it is moved only when asked again, sure.
     */
    case PastBlockDate;

    /**
     * A Visit List block on a date that has passed, given another provider: its patients stay
     * with the old provider (they are history), so it is changed only when asked again, sure.
     */
    case PastBlockProvider;
    /** Dropped on a Visit List that is no longer there (no block of the provider starts then). */
    case NoList;

    /** Only checked, not saved (a drag asking before it saves): it would be saved. */
    case Allowed;
}
