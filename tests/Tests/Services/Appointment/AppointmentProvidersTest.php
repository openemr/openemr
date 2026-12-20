<?php

/**
 * AppointmentProviders against the database: the editor keeps an appointment's own
 * inactive providers in its list, and no one else's.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

use OpenEMR\Appointment\AppointmentProviders;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class AppointmentProvidersTest extends TestCase
{
    private const MARKER = 'test-fixture-appointment-providers';

    private int $activeId;
    private int $inactiveId;
    private int $otherInactiveId;

    protected function setUp(): void
    {
        $this->activeId = $this->insertProvider('active', 1);
        $this->inactiveId = $this->insertProvider('inactive', 0);
        $this->otherInactiveId = $this->insertProvider('other-inactive', 0);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::MARKER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username LIKE ?', [self::MARKER . '%']);
    }

    public function testNewAppointmentListsOnlyActiveProviders(): void
    {
        $ids = self::ids(AppointmentProviders::forEditor(0));

        $this->assertContains($this->activeId, $ids);
        $this->assertNotContains($this->inactiveId, $ids);
        $this->assertNotContains($this->otherInactiveId, $ids);
    }

    public function testEditedAppointmentKeepsItsOwnInactiveProvider(): void
    {
        $eid = $this->insertEvent($this->inactiveId, 0);

        $providers = AppointmentProviders::forEditor($eid);
        $ids = self::ids($providers);

        $this->assertContains($this->activeId, $ids);
        $this->assertContains($this->inactiveId, $ids);
        $this->assertNotContains($this->otherInactiveId, $ids, 'another inactive provider stays out');
        $this->assertFalse(self::row($providers, $this->inactiveId)['active']);
        $this->assertTrue(self::row($providers, $this->activeId)['active']);
    }

    public function testMultiProviderAppointmentKeepsEveryProviderInItsGroup(): void
    {
        $multiple = $this->unusedMultipleKey();
        $eid = $this->insertEvent($this->activeId, $multiple);
        $this->insertEvent($this->inactiveId, $multiple);

        $ids = self::ids(AppointmentProviders::forEditor($eid));

        $this->assertContains($this->inactiveId, $ids);
        $this->assertNotContains($this->otherInactiveId, $ids);
    }

    private function insertProvider(string $suffix, int $active): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO users (username, fname, lname, authorized, active) VALUES (?, ?, ?, 1, ?)',
            [self::MARKER . '-' . $suffix, 'Provider', $suffix, $active]
        );
    }

    private function insertEvent(int $providerId, int $multiple): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO openemr_postcalendar_events
            (
                uuid,
                pc_catid,
                pc_multiple,
                pc_aid,
                pc_pid,
                pc_title,
                pc_time,
                pc_eventDate,
                pc_duration, pc_recurrtype, pc_startTime, pc_endTime, pc_eventstatus
            )
            VALUES (
                UNHEX(REPLACE(UUID(), '-', '')), 5, ?, ?, '', ?, NOW(), '2031-01-06',
                900, 0, '09:00:00', '09:15:00', 1
            )
            SQL,
            [$multiple, (string) $providerId, self::MARKER]
        );
    }

    private function unusedMultipleKey(): int
    {
        $max = QueryUtils::fetchSingleValue(
            'SELECT MAX(pc_multiple) AS max_multiple FROM openemr_postcalendar_events',
            'max_multiple'
        );
        return (is_numeric($max) ? (int) $max : 0) + 1;
    }

    /**
     * @param list<array{id: int, fname: string, lname: string, active: bool}> $providers
     * @return list<int>
     */
    private static function ids(array $providers): array
    {
        return array_map(static fn(array $provider): int => $provider['id'], $providers);
    }

    /**
     * @param list<array{id: int, fname: string, lname: string, active: bool}> $providers
     * @return array{id: int, fname: string, lname: string, active: bool}
     */
    private static function row(array $providers, int $id): array
    {
        foreach ($providers as $provider) {
            if ($provider['id'] === $id) {
                return $provider;
            }
        }
        // @codeCoverageIgnoreStart
        // Defensive: only reached when a test's assertContains() already failed,
        // which a passing CI run never does.
        self::fail('provider ' . $id . ' is not in the list');
        // @codeCoverageIgnoreEnd
    }
}
