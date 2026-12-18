<?php

/**
 * Variant selects which historical bitmap behavior to reproduce.
 * Staff matches interface/main/calendar/find_appt_popup.php::doOneDay().
 * Portal matches portal/find_appt_popup_user.php::portal_doOneDay().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Calendar;

/**
 * Variant selects which historical bitmap behavior to reproduce.
 */
enum AvailabilityVariant: int
{
    case Staff = 1;
    case Portal = 2;
}
