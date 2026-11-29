<?php

/**
 * RescheduleResult
 *
 * What came of a request to move an appointment to another date.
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
    /** The appointment is on the new date. */
    case Moved;

    /** No such appointment. */
    case NotFound;

    /** Not a patient appointment (no patient, or a group session). */
    case NotAPatientAppointment;

    /** A repeating appointment: the dialog asks which dates to change. */
    case Repeating;

    /** An appointment with several providers (copies sharing pc_multiple): the dialog moves them together. */
    case MultipleProviders;

    /** The appointment is no longer on the date the calendar showed: someone else changed it. */
    case Changed;

    /** The new date is the date it is on. */
    case SameDate;
}
