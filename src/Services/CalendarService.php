<?php

/**
 * CalendarService: the facilities and warehouses a user may access, and the configured
 * weekend days (moved here from library/calendar.inc.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Mike German <mike@stepsventures.com>
 * @copyright Copyright (c) 2005 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Mike German <mike@stepsventures.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

class CalendarService extends BaseService
{
    public const TABLE_NAME = 'users_facility';

    /**
     * Binds the service to the users_facility table; the lookups themselves are static.
     */
    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    /**
     * The facilities the user may access, for calendar or (with $inventory) inventory use.
     *
     * Every facility is returned unless the matching restriction global is on and the user
     * has at least one users_facility entry. A restricted user gets their default facility
     * and the listed ones.
     *
     * $orderBy is placed into the SQL as is, so it must never come from user input.
     *
     * @return list<array<mixed>> rows with id, name, color and inactive
     */
    public static function getUserFacilities(mixed $userId, string $orderBy = 'id', bool $inventory = false): array
    {
        $restrict = OEGlobalsBag::getInstance()->getBoolean(
            $inventory ? 'gbl_fac_warehouse_restrictions' : 'restrict_user_facility'
        );
        if ($restrict) {
            // No entries in this table means the user is not restricted.
            $count = QueryUtils::fetchSingleValue(
                "SELECT count(*) AS count FROM users_facility WHERE tablename = 'users' AND table_id = ?",
                'count',
                [$userId]
            );
            $restrict = is_numeric($count) && (int) $count > 0;
        }

        if (!$restrict) {
            return QueryUtils::fetchRecords(
                "SELECT id, name, color, inactive FROM facility ORDER BY " . $orderBy
            );
        }

        $sql = <<<'SQL'
        SELECT
            f.id,
            f.name,
            f.color,
            f.inactive
        FROM facility AS f
        JOIN users AS u ON u.id = ?
        WHERE f.id = u.facility_id OR f.id IN (
            SELECT DISTINCT uf.facility_id
            FROM users_facility AS uf
            WHERE uf.tablename = 'users' AND uf.table_id = u.id
        )
        SQL;

        return QueryUtils::fetchRecords($sql . " ORDER BY f." . $orderBy, [$userId]);
    }

    /**
     * The warehouse ids granted to the user at the facility. Blank ids are left out.
     *
     * @return list<mixed>
     */
    public static function getUserWarehouseIds(mixed $userId, mixed $facilityId): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT warehouse_id FROM users_facility WHERE tablename = ? AND table_id = ? AND facility_id = ?",
            ['users', $userId, $facilityId]
        );

        $warehouseIds = [];
        foreach ($rows as $row) {
            if ($row['warehouse_id'] === '') {
                continue;
            }
            $warehouseIds[] = $row['warehouse_id'];
        }
        return $warehouseIds;
    }

    /**
     * Whether $day (0 for Sunday through 6 for Saturday, as a number or a numeric string)
     * is one of the configured weekend days.
     */
    public static function isWeekendDay(mixed $day): bool
    {
        return in_array($day, OEGlobalsBag::getInstance()->all('weekend_days'));
    }
}
