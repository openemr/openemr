<?php

/**
 * Database tests for LineControlNumbers: whether the REF*6R numbers a payer returned
 * are charges of the claim its claim id named.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\EraPosting;

use OpenEMR\Billing\EraPosting\LineControlNumbers;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

class LineControlNumbersTest extends TestCase
{
    private const PID = 99990051;
    private const ENC = 99990151;
    private const OTHER_PID = 99990052;

    protected function setUp(): void
    {
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testTheClaimsOwnChargesNameNoOtherClaim(): void
    {
        $first = $this->addCharge(self::PID, self::ENC, true);
        // A line taken off the fee sheet after billing keeps its id.
        $removed = $this->addCharge(self::PID, self::ENC, false);

        $this->assertFalse(LineControlNumbers::nameAnotherClaim([(string) $first, (string) $removed, (string) $first], self::PID, self::ENC));
    }

    public function testAChargeOfAnotherPatientOrEncounterNamesAnotherClaim(): void
    {
        $own = $this->addCharge(self::PID, self::ENC, true);
        $otherPatient = $this->addCharge(self::OTHER_PID, self::ENC, true);
        $otherEncounter = $this->addCharge(self::PID, self::ENC + 1, true);

        $this->assertTrue(LineControlNumbers::nameAnotherClaim([(string) $otherPatient], self::PID, self::ENC));
        $this->assertTrue(LineControlNumbers::nameAnotherClaim([(string) $own, (string) $otherEncounter], self::PID, self::ENC));
    }

    public function testNumbersThatAreNotChargesDecideNothing(): void
    {
        $this->assertFalse(LineControlNumbers::nameAnotherClaim([], self::PID, self::ENC));
        $this->assertFalse(LineControlNumbers::nameAnotherClaim(['', 'A1B2', '12.5', '999999999999'], self::PID, self::ENC));
    }

    private function addCharge(int $pid, int $encounter, bool $active): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, provider_id, user, groupname, authorized, "
            . "encounter, code_text, billed, activity, fee, units, modifier) "
            . "VALUES ('2026-09-15 00:00:00', 'CPT4', '99213', ?, 1, 1, 'Default', 1, ?, 'test', 1, ?, 100.00, 1, '')",
            [$pid, $encounter, $active ? 1 : 0]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid IN (?, ?)', [self::PID, self::OTHER_PID]);
    }
}
