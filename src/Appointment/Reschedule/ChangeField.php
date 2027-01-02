<?php

/**
 * A line of the calendar's hover box that can be changed in place, other than the date
 * (which AppointmentReschedule moves). The value is what the box posts. Each line is picked
 * from a list, except the comment, the follow-up interval and the reasons, which are typed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Appointment\FollowupInterval;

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

    /** The appointment's follow-up interval (pc_followup_interval), typed in the box; it may be cleared. */
    case FollowupInterval = 'followup';

    /** Why the patient is coming (pc_reason), one or more reasons separated by "; "; it may be cleared. */
    case Reason = 'reason';

    /**
     * Whether the value is picked from a list (ChangeChoices); otherwise it is typed.
     */
    public function isPicked(): bool
    {
        return $this->maxLength() === null;
    }

    /**
     * The longest typed value the box saves, in characters; null for a line picked from a list.
     */
    public function maxLength(): ?int
    {
        return match ($this) {
            self::Comment => AppointmentChange::MAX_COMMENT,
            self::FollowupInterval => FollowupInterval::MAX_LENGTH,
            self::Reason => AppointmentReason::MAX_LENGTH,
            self::Order, self::Stop, self::Time, self::Provider, self::Facility, self::Category, self::Status => null,
        };
    }

    /**
     * Whether the line may be empty, before or after: a typed line, or a Stop # (none).
     */
    public function mayBeEmpty(): bool
    {
        return !$this->isPicked() || $this === self::Stop;
    }
}
