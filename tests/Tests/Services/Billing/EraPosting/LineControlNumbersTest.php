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

final class LineControlNumbersTest extends TestCase
{
    private const PID = 99990051;
    private const ENC = 99990151;
    private const OTHER_PID = 99990052;
    private const FIRST_CHARGE = 999900510;

    private int $charges = 0;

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

        $this->assertFalse(LineControlNumbers::nameAnotherClaim([$first, $removed, $first], self::PID, self::ENC));
    }

    public function testAChargeOfAnotherPatientOrEncounterNamesAnotherClaim(): void
    {
        $own = $this->addCharge(self::PID, self::ENC, true);
        $otherPatient = $this->addCharge(self::OTHER_PID, self::ENC, true);
        $otherEncounter = $this->addCharge(self::PID, self::ENC + 1, true);

        $this->assertTrue(LineControlNumbers::nameAnotherClaim([$otherPatient], self::PID, self::ENC));
        $this->assertTrue(LineControlNumbers::nameAnotherClaim([$own, $otherEncounter], self::PID, self::ENC));
    }

    public function testANumberFromOneTo999IsTakenForTheLineCounterAndDecidesNothing(): void
    {
        // Another patient's charge with a three-digit id: the one this site has, or one made for the test.
        $low = QueryUtils::fetchSingleValue(
            'SELECT id FROM billing WHERE id BETWEEN 1 AND 999 AND pid != ? ORDER BY id LIMIT 1',
            'id',
            [self::PID]
        );
        if (!is_numeric($low)) {
            $low = $this->addCharge(self::OTHER_PID, self::ENC, true, 999);
        }

        $lowCandidates = LineControlNumbers::fromEra([
            'line_control_numbers' => [(string) $low, '1', '2', '0999'],
        ]);
        $this->assertFalse(LineControlNumbers::nameAnotherClaim($lowCandidates, self::PID, self::ENC));

        $high = $this->addCharge(self::OTHER_PID, self::ENC, true, 1000 + self::FIRST_CHARGE);
        $highCandidates = LineControlNumbers::fromEra([
            'line_control_numbers' => [(string) $low, (string) $high],
        ]);
        $this->assertTrue(LineControlNumbers::nameAnotherClaim($highCandidates, self::PID, self::ENC));
    }

    public function testCandidateListDropsLineCountersAndKeepsIdsAbove999(): void
    {
        $high = $this->addCharge(self::OTHER_PID, self::ENC, true, 1000 + self::FIRST_CHARGE);
        $candidates = LineControlNumbers::fromEra(['line_control_numbers' => ['1', '2', '0999', (string) $high]]);

        $this->assertSame([$high], $candidates);
        $this->assertTrue(LineControlNumbers::nameAnotherClaim($candidates, self::PID, self::ENC));
    }

    public function testCandidateListNormalizesIntegerIdsAndDropsIntegerLineCounters(): void
    {
        $this->assertSame(
            [1000 + self::FIRST_CHARGE],
            LineControlNumbers::fromEra(['line_control_numbers' => [999, 1000 + self::FIRST_CHARGE]])
        );
    }

    public function testNumbersThatAreNotChargesDecideNothing(): void
    {
        $this->assertFalse(LineControlNumbers::nameAnotherClaim([], self::PID, self::ENC));
        $this->assertSame([], LineControlNumbers::fromEra([
            'line_control_numbers' => ['', 'A1B2', '12.5', '9999999999999999999999'],
        ]));
    }

    /**
     * @param ?int $id billing.id; by default one above 999, as only those count
     */
    private function addCharge(int $pid, int $encounter, bool $active, ?int $id = null): int
    {
        $id ??= self::FIRST_CHARGE + $this->charges++;
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (id, date, code_type, code, pid, provider_id, user, groupname, authorized, "
                . "encounter, code_text, billed, activity, fee, units, modifier) "
                . "VALUES (?, '2026-09-15 00:00:00', 'CPT4', '99213', ?, 1, 1, 'Default', 1, ?, 'test', 1, ?, 100.00, 1, '')",
            [$id, $pid, $encounter, $active ? 1 : 0]
        );
        return $id;
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid IN (?, ?)', [self::PID, self::OTHER_PID]);
    }
}
