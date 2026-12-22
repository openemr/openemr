<?php

/**
 * Why a Total Schedule's dates or providers were refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

enum ScheduleRangeProblem
{
    /** A date isn't a real Y-m-d date, or a provider isn't a positive ID. */
    case NotUnderstood;

    /** The last date is before the first. */
    case EndsBeforeStart;

    /** More days than the Calendar setting allows in one page. */
    case TooLong;
}
