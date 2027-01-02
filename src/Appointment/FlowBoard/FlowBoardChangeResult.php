<?php

/**
 * The outcome of a change on the Flow Board.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

enum FlowBoardChangeResult
{
    case Saved;
    /** No patient appointment with that event ID. */
    case NotFound;
    /** A repeating appointment: its date has to be split off in the appointment dialog first. */
    case Repeating;
    case UnknownStatus;
    case UnknownRoom;
    case UnknownCategory;
    case UnknownProvider;
    /** A provider change for a Visit List patient: its list moves in the appointment dialog. */
    case VisitList;
    /** A visit type or provider change for an appointment with several providers: the dialog keeps the set alike. */
    case ProviderGroup;
    /** The patient tracker refused the save, for a reason the checks before it didn't catch. */
    case Refused;
    /** A visit type or provider change by a user who may only view appointments. */
    case NotAllowed;
    /** The appointment was moved to another date since the board showed it. */
    case Changed;
}
