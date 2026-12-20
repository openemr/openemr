<?php

/**
 * Whose facilities limit the providers a schedule window offers: the calendar's own rule
 * (interface/main/calendar/index.php). With "Restrict Users to Facilities" on, a user who isn't
 * an authorized provider sees only the providers of their own facilities. The schedule windows'
 * entry points pass the answer to ScheduleLoader's facilityUserId.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class ScheduleFacilityLimit
{
    /**
     * The signed-in user's ID when their facilities limit the providers, else null.
     *
     * @param bool $restrictUserFacility the restrict_user_facility setting
     */
    public static function userId(SessionInterface $session, bool $restrictUserFacility): ?int
    {
        if (!$restrictUserFacility || in_array($session->get('userauthorized'), [1, '1'], true)) {
            return null;
        }
        $userId = $session->get('authUserID');
        if (is_int($userId)) {
            return $userId;
        }
        // No user ID limits to no facility at all, as an unknown user (0) does in the query.
        return is_string($userId) && ctype_digit($userId) ? (int) $userId : 0;
    }
}
