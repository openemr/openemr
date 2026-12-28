<?php

/**
 * Thin delegators kept for the existing call sites of library/calendar.inc.php.
 * The bodies live in CalendarService; see the migration tracker, openemr/openemr#11674.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Mike German <mike@stepsventures.com>
 * @copyright Copyright (c) 2005 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Mike German <mike@stepsventures.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Services\CalendarService;
use OpenEMR\Services\HolidayService;

// Returns an array of the facility ids and names that the user is allowed to access.
// Access might be for inventory purposes ($inventory=true) or calendar purposes.
//
function getUserFacilities($uID, $orderby = 'id', $inventory = false): array
{
    return CalendarService::getUserFacilities($uID, is_string($orderby) ? $orderby : 'id', (bool) $inventory);
}

// Returns an array of warehouse IDs for the given user and facility.
function getUserFacWH($uID, $fID): array
{
    return CalendarService::getUserWarehouseIds($uID, $fID);
}

/**
 * Check if day is weekend day
 *
 * @param int $day
 */
function is_weekend_day($day): bool
{
    return CalendarService::isWeekendDay($day);
}

/**
 * Returns true when $date (YYYY-MM-DD or YYYY/MM/DD) is a holiday/closed date.
 */
function is_holiday(string $date): bool
{
    /** @var HolidayService|null $service */
    static $service = null;
    $service ??= HolidayService::createForLegacyContext();
    return $service->isHoliday($date);
}
