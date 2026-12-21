<?php

/**
 * A line of the calendar's hover box that can be changed in place, other than the date
 * (which AppointmentReschedule moves). The value is what the box posts. Each line is picked
 * from a list, except the comment, which is typed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

enum ChangeField: string
{
    /**
     * A Visit List patient's place on its list (pc_visit_seq), 1 to the list's length; the
     * others on its list move to make room.
     */
    case Order = 'order';

    /** A Visit List patient's Stop # (pc_visit_stop), shared by patients at one address; it may be cleared. */
    case Stop = 'stop';

    /** The start time (H:i); the length is kept. */
    case Time = 'time';

    /** The provider (users.id). */
    case Provider = 'provider';

    /** The facility (facility.id). */
    case Facility = 'facility';

    /** The category (openemr_postcalendar_categories.pc_catid). */
    case Category = 'category';

    /** The appointment status (list_options apptstat option_id). */
    case Status = 'status';

    /** The appointment's comment (pc_hometext), typed in the box; it may be cleared. */
    case Comment = 'comment';

    /**
     * Whether the patient confirmed the appointment (pc_confirmation, list_options apptconfirm
     * option_id); it may be cleared (not contacted yet).
     */
    case Confirmation = 'confirmation';

    /**
     * Whether the value is picked from a list (ChangeChoices); otherwise it is typed.
     */
    public function isPicked(): bool
    {
        return $this !== self::Comment;
    }

    /**
     * Whether the line may be empty, before or after: a comment, a Stop # (none), or a
     * confirmation (not contacted yet).
     */
    public function mayBeEmpty(): bool
    {
        return in_array($this, [self::Comment, self::Stop, self::Confirmation], true);
    }
}
