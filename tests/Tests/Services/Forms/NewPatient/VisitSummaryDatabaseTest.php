<?php

/**
 * The visit summary's query: both facilities, left joined.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\NewPatient;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Forms\NewPatient\VisitSummary;
use PHPUnit\Framework\TestCase;

final class VisitSummaryDatabaseTest extends TestCase
{
    /** Ids well above what the test database hands out. */
    private const PID = 990000001;
    private const FORM_ID = 990000001;
    private const ENCOUNTER = 990000001;
    private const SERVICE_FACILITY = 990000001;
    private const BILLING_FACILITY = 990000002;
    private const GONE_FACILITY = 990000003;

    protected function setUp(): void
    {
        $this->clear();
        foreach ([self::SERVICE_FACILITY => 'Whately Clinic', self::BILLING_FACILITY => 'Valley Medical Group'] as $id => $name) {
            QueryUtils::sqlStatementThrowException('INSERT INTO facility (id, name) VALUES (?, ?)', [$id, $name]);
        }
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    public function testBothFacilityNamesComeWithTheVisit(): void
    {
        $this->visit(self::SERVICE_FACILITY, self::BILLING_FACILITY);

        $rows = VisitSummary::rows(self::PID, self::FORM_ID);

        $this->assertCount(1, $rows);
        $this->assertSame('Whately Clinic', $rows[0]['facility_name']);
        $this->assertSame('Valley Medical Group', $rows[0]['billing_facility_name']);
    }

    public function testAVisitWhoseFacilityIsGoneIsStillFound(): void
    {
        $this->visit(self::GONE_FACILITY, self::BILLING_FACILITY);

        $rows = VisitSummary::rows(self::PID, self::FORM_ID);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['facility_name']);
        $this->assertSame('Valley Medical Group', $rows[0]['billing_facility_name']);
    }

    public function testAnotherPatientsVisitIsNotFound(): void
    {
        $this->visit(self::SERVICE_FACILITY, self::BILLING_FACILITY);

        $this->assertSame([], VisitSummary::rows(self::PID + 1, self::FORM_ID));
    }

    private function visit(int $facilityId, int $billingFacilityId): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_encounter (id, pid, encounter, date, facility_id, billing_facility) VALUES (?, ?, ?, NOW(), ?, ?)',
            [self::FORM_ID, self::PID, self::ENCOUNTER, $facilityId, $billingFacilityId]
        );
    }

    private function clear(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE id = ?', [self::FORM_ID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM facility WHERE id IN (?, ?, ?)',
            [self::SERVICE_FACILITY, self::BILLING_FACILITY, self::GONE_FACILITY]
        );
    }
}
