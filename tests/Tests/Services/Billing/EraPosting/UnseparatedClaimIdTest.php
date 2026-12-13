<?php

/**
 * Database tests for UnseparatedClaimId: a claim id a payer returned without its
 * separator, which can spell more than one patient and encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\EraPosting;

use OpenEMR\Billing\EraPosting\UnseparatedClaimId;
use OpenEMR\Billing\SLEOB;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

class UnseparatedClaimIdTest extends TestCase
{
    /** Two patients of one name: "99990213" is the first's encounter 13 and the second's encounter 3. */
    private const PID = 999902;
    private const ENC = 13;
    private const NAMESAKE_PID = 9999021;
    private const NAMESAKE_ENC = 3;
    private const OTHER_PID = 99990277;
    private const CLAIM_ID = '99990213';

    protected function setUp(): void
    {
        $this->cleanUp();
        foreach ([[self::PID, 'Ambig', 'Testcase'], [self::NAMESAKE_PID, 'Ambig', 'Testcase'], [self::OTHER_PID, 'Other', 'Person']] as [$pid, $fname, $lname]) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_data (pid, uuid, fname, lname, `date`) VALUES (?, ?, ?, ?, NOW())',
                [$pid, random_bytes(16), $fname, $lname]
            );
        }
        $this->addEncounter(self::PID, self::ENC);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testTheOnlyPatientOfTheNameWithThatEncounterIsTaken(): void
    {
        // The namesake's pid is a prefix of the claim id too, but it has no encounter 3.
        $match = $this->resolve();

        $this->assertSame([self::PID, self::ENC, false], [$match->pid, $match->encounter, $match->ambiguous]);
    }

    public function testTwoPatientsOfTheNameWithTheirEncountersAreAmbiguous(): void
    {
        $this->addEncounter(self::NAMESAKE_PID, self::NAMESAKE_ENC);

        $match = $this->resolve();

        $this->assertSame([0, 0, true], [$match->pid, $match->encounter, $match->ambiguous]);
    }

    public function testTheLineControlNumberSettlesAnAmbiguousClaimId(): void
    {
        $this->addEncounter(self::NAMESAKE_PID, self::NAMESAKE_ENC);
        $line = $this->addCharge(self::PID, self::ENC);
        $namesakeLine = $this->addCharge(self::NAMESAKE_PID, self::NAMESAKE_ENC);

        $match = $this->resolve([(string) $line]);
        $this->assertSame([self::PID, self::ENC, false], [$match->pid, $match->encounter, $match->ambiguous]);

        $match = $this->resolve([(string) $namesakeLine]);
        $this->assertSame([self::NAMESAKE_PID, self::NAMESAKE_ENC, false], [$match->pid, $match->encounter, $match->ambiguous]);
    }

    public function testTheLineControlNumberIsEnoughWhenTheNameDoesNotMatch(): void
    {
        $line = $this->addCharge(self::PID, self::ENC);

        $match = UnseparatedClaimId::resolve(self::CLAIM_ID, 'TESTCASE-SMITH', 'AMBIG', [(string) $line]);

        $this->assertSame([self::PID, self::ENC, false], [$match->pid, $match->encounter, $match->ambiguous]);
    }

    public function testLineControlNumbersTheClaimIdDoesNotSpellDecideNothing(): void
    {
        $this->addEncounter(self::NAMESAKE_PID, self::NAMESAKE_ENC);
        $this->addEncounter(self::OTHER_PID, 5);
        $elsewhere = $this->addCharge(self::OTHER_PID, 5);
        $line = $this->addCharge(self::PID, self::ENC);
        $namesakeLine = $this->addCharge(self::NAMESAKE_PID, self::NAMESAKE_ENC);

        foreach ([[(string) $elsewhere], [(string) $line, (string) $namesakeLine], ['0'], ['ABC']] as $numbers) {
            $match = $this->resolve($numbers);
            $this->assertSame([0, 0, true], [$match->pid, $match->encounter, $match->ambiguous], implode(',', $numbers));
        }
    }

    public function testAClaimIdNoPatientOfTheNameSpellsIsNotResolved(): void
    {
        foreach ([['99990213', 'NOBODY', 'AMBIG'], ['9999020', 'TESTCASE', 'AMBIG'], ['999902', 'TESTCASE', 'AMBIG'], ['SMI00123RR', 'TESTCASE', 'AMBIG'], ['', 'TESTCASE', 'AMBIG']] as [$claimId, $lname, $fname]) {
            $match = UnseparatedClaimId::resolve($claimId, $lname, $fname, []);
            $this->assertSame([0, 0, false], [$match->pid, $match->encounter, $match->ambiguous], $claimId);
        }
    }

    public function testTheInvoiceNumberLookupReadsTheParsedLinesAndReportsAnAmbiguousId(): void
    {
        $this->addEncounter(self::NAMESAKE_PID, self::NAMESAKE_ENC);
        $line = $this->addCharge(self::NAMESAKE_PID, self::NAMESAKE_ENC);
        $out = ['our_claim_id' => self::CLAIM_ID, 'patient_lname' => 'TESTCASE', 'patient_fname' => 'AMBIG'];

        $this->assertSame([0, 0, self::CLAIM_ID, true], SLEOB::slInvoiceNumber($out));

        // As ParseERA::parseERA() hands the claim to its callback.
        $parsed = [
            'our_claim_id' => self::CLAIM_ID,
            'patient_lname' => 'TESTCASE',
            'patient_fname' => 'AMBIG',
            'svc' => [['code' => '99213', 'line_ctrl' => (string) $line]],
        ];
        $this->assertSame(
            [self::NAMESAKE_PID, self::NAMESAKE_ENC, self::NAMESAKE_PID . '-' . self::NAMESAKE_ENC, false],
            SLEOB::slInvoiceNumber($parsed)
        );

        // As the posting classes list them.
        $key = ['our_claim_id' => self::CLAIM_ID, 'patient_lname' => 'TESTCASE', 'patient_fname' => 'AMBIG', 'line_control_numbers' => [(string) $line]];
        $this->assertSame(
            [self::NAMESAKE_PID, self::NAMESAKE_ENC, self::NAMESAKE_PID . '-' . self::NAMESAKE_ENC, false],
            SLEOB::slInvoiceNumber($key)
        );
    }

    /**
     * @param list<string> $lineControlNumbers
     */
    private function resolve(array $lineControlNumbers = []): UnseparatedClaimId
    {
        return UnseparatedClaimId::resolve(self::CLAIM_ID, 'TESTCASE', 'AMBIG', $lineControlNumbers);
    }

    private function addEncounter(int $pid, int $encounter): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, '2026-09-15 00:00:00')",
            [$pid, $encounter]
        );
    }

    /**
     * @return int billing.id, what the 837 sends as the line item control number
     */
    private function addCharge(int $pid, int $encounter): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO billing (date, code_type, code, pid, provider_id, user, groupname, authorized, "
            . "encounter, code_text, billed, activity, fee, units, modifier) "
            . "VALUES ('2026-09-15 00:00:00', 'CPT4', '99213', ?, 1, 1, 'Default', 1, ?, 'test', 1, 1, 100.00, 1, '')",
            [$pid, $encounter]
        );
    }

    private function cleanUp(): void
    {
        foreach ([self::PID, self::NAMESAKE_PID, self::OTHER_PID] as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$pid]);
        }
    }
}
