<?php

/**
 * CalendarServiceTest.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Mike German <mike@stepsventures.com>
 * @copyright Copyright (c) 2026 Mike German <mike@stepsventures.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\CalendarService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for the functions of library/calendar.inc.php.
 */
final class CalendarServiceTest extends TestCase
{
    private const NAME_PREFIX = 'calendar-test-';
    private const GLOBAL_KEYS = ['restrict_user_facility', 'gbl_fac_warehouse_restrictions', 'weekend_days'];

    /** A users.id no fixture uses. */
    private const USER_ID = 987650001;

    /** @var array<string, array{bool, mixed}> */
    private array $originalGlobals = [];

    /** @var list<int> ids of the fixture facilities, in insertion order */
    private array $facilityIds = [];

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach (self::GLOBAL_KEYS as $key) {
            $this->originalGlobals[$key] = [$globals->has($key), $globals->get($key)];
        }
        $this->deleteFixtureRows();
        // Inserted out of alphabetical order so ordering by id and by name differ.
        $this->facilityIds = [
            $this->insertFacility('c', '#111111', 0),
            $this->insertFacility('a', '#222222', 1),
            $this->insertFacility('b', '#333333', 0),
        ];
        QueryUtils::sqlInsert(
            "INSERT INTO `users` (`id`, `username`, `facility_id`) VALUES (?, ?, ?)",
            [self::USER_ID, self::NAME_PREFIX . 'user', $this->facilityIds[0]]
        );
    }

    protected function tearDown(): void
    {
        $this->deleteFixtureRows();
        $globals = OEGlobalsBag::getInstance();
        foreach ($this->originalGlobals as $key => [$existed, $value]) {
            if ($existed) {
                $globals->set($key, $value);
            } else {
                $globals->remove($key);
            }
        }
    }

    private function deleteFixtureRows(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM `users_facility` WHERE `table_id` = ?", [self::USER_ID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `users` WHERE `id` = ?", [self::USER_ID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `facility` WHERE `name` LIKE ?", [self::NAME_PREFIX . '%']);
    }

    private function insertFacility(string $suffix, string $color, int $inactive): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO `facility` (`name`, `color`, `inactive`) VALUES (?, ?, ?)",
            [self::NAME_PREFIX . $suffix, $color, $inactive]
        );
    }

    private function grant(int $facilityId, string $warehouseId = '', string $tableName = 'users'): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `users_facility` (`tablename`, `table_id`, `facility_id`, `warehouse_id`) VALUES (?, ?, ?, ?)",
            [$tableName, self::USER_ID, $facilityId, $warehouseId]
        );
    }

    private function restrict(bool $calendar, bool $warehouse): void
    {
        OEGlobalsBag::getInstance()->set('restrict_user_facility', $calendar ? '1' : '0');
        OEGlobalsBag::getInstance()->set('gbl_fac_warehouse_restrictions', $warehouse ? '1' : '0');
    }

    /**
     * The fixture facilities' names, without the prefix, in result order.
     *
     * @param array<mixed> $rows
     * @return list<string>
     */
    private function fixtureSuffixes(array $rows): array
    {
        $suffixes = [];
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $name = $row['name'] ?? null;
            $this->assertIsString($name);
            if (str_starts_with($name, self::NAME_PREFIX)) {
                $suffixes[] = substr($name, strlen(self::NAME_PREFIX));
            }
        }
        return $suffixes;
    }

    #[Test]
    public function unrestrictedUserGetsEveryFacilityOrderedById(): void
    {
        $this->restrict(false, false);
        $this->grant($this->facilityIds[1]);

        $rows = getUserFacilities(self::USER_ID);

        $this->assertSame(['c', 'a', 'b'], $this->fixtureSuffixes($rows));
        $this->assertIsArray($rows[0]);
        $this->assertSame(['id', 'name', 'color', 'inactive'], array_keys($rows[0]));
    }

    #[Test]
    public function orderByColumnIsHonoured(): void
    {
        $this->restrict(false, false);
        $this->assertSame(['a', 'b', 'c'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID, 'name')));

        $this->restrict(true, false);
        $this->grant($this->facilityIds[1]);
        $this->assertSame(['a', 'c'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID, 'name')));
    }

    #[Test]
    public function restrictedUserWithoutGrantsGetsEveryFacility(): void
    {
        $this->restrict(true, false);

        $this->assertSame(['c', 'a', 'b'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID)));
    }

    #[Test]
    public function grantsUnderAnotherTableNameDoNotRestrict(): void
    {
        $this->restrict(true, false);
        $this->grant($this->facilityIds[1], '', 'patient_data');

        $this->assertSame(['c', 'a', 'b'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID)));
    }

    #[Test]
    public function restrictedUserGetsTheDefaultFacilityAndTheGrantedOnes(): void
    {
        $this->restrict(true, false);
        $this->grant($this->facilityIds[2]);
        // Another table's grant for the same id adds nothing.
        $this->grant($this->facilityIds[1], '', 'patient_data');

        $rows = getUserFacilities(self::USER_ID);

        $this->assertSame(['c', 'b'], $this->fixtureSuffixes($rows));
        $this->assertCount(2, $rows);
    }

    #[Test]
    public function inventoryLookupsFollowTheWarehouseSettingOnly(): void
    {
        $this->grant($this->facilityIds[2]);

        $this->restrict(true, false);
        $this->assertSame(['c', 'a', 'b'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID, 'id', true)));

        $this->restrict(false, true);
        $this->assertSame(['c', 'b'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID, 'id', true)));
        $this->assertSame(['c', 'a', 'b'], $this->fixtureSuffixes(getUserFacilities(self::USER_ID)));
    }

    #[Test]
    public function warehousesAreThoseOfTheUserAndFacilityWithBlanksSkipped(): void
    {
        $this->grant($this->facilityIds[0]);
        $this->grant($this->facilityIds[0], 'wh1');
        $this->grant($this->facilityIds[0], 'wh2');
        $this->grant($this->facilityIds[1], 'wh3');
        $this->grant($this->facilityIds[0], 'wh4', 'patient_data');

        $warehouses = getUserFacWH(self::USER_ID, $this->facilityIds[0]);
        sort($warehouses);

        $this->assertSame(['wh1', 'wh2'], $warehouses);
        $this->assertSame([], getUserFacWH(self::USER_ID, $this->facilityIds[2]));
    }

    #[Test]
    public function weekendDayComparesLooselyAgainstTheConfiguredDays(): void
    {
        OEGlobalsBag::getInstance()->set('weekend_days', [6, 0]);

        $this->assertTrue(is_weekend_day(6));
        $this->assertTrue(is_weekend_day(0));
        $this->assertFalse(is_weekend_day(1));

        // The docblock says int, but callers can hand over date('w'), a string.
        $isWeekendDay = new \ReflectionFunction('is_weekend_day');
        $this->assertTrue($isWeekendDay->invoke('0'));
        $this->assertFalse($isWeekendDay->invoke('5'));
    }

    #[Test]
    public function serviceMethodsAnswerLikeTheLegacyFunctions(): void
    {
        $this->restrict(true, true);
        $this->grant($this->facilityIds[2], 'wh1');
        OEGlobalsBag::getInstance()->set('weekend_days', [6, 0]);

        $this->assertSame(getUserFacilities(self::USER_ID), CalendarService::getUserFacilities(self::USER_ID));
        $this->assertSame(['c', 'b'], $this->fixtureSuffixes(CalendarService::getUserFacilities(self::USER_ID, 'id', true)));
        $this->assertSame(['wh1'], CalendarService::getUserWarehouseIds(self::USER_ID, $this->facilityIds[2]));
        $this->assertTrue(CalendarService::isWeekendDay('6'));
        $this->assertFalse(CalendarService::isWeekendDay(2));
    }
}
