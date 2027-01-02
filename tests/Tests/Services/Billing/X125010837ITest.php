<?php

/**
 * Database-backed coverage that UB-04 and 837I build the claim for the
 * payer selected in the Billing Manager rather than the stored billing.payer_id,
 * without overwriting the stored claim during Validate Only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\X125010837I;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class X125010837ITest extends TestCase
{
    private const PID = 99990089;
    private const ENC = 99990189;
    private const PRIMARY = 99990289;
    private const SECONDARY = 99990290;
    private const FACILITY = 99990389;
    private const PARTNER = 99990489;
    private const ADDRESS_PRIMARY = 99990589;
    private const ADDRESS_SECONDARY = 99990590;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO facility (id, name, street, city, state, postal_code, phone, attn, federal_ein, facility_npi, pos_code, " .
            "billing_location, accepts_assignment) " .
            "VALUES (?, 'TEST HOSPITAL', '1 MAIN ST', 'TEST CITY', 'CA', '90210', '2025550100', 'BILLING', '123456789', '1234567893', '21', 1, 1)",
            [self::FACILITY]
        );
        foreach (
            [
                [self::PRIMARY, 'PRIMARY PAYER', 'PP001', self::ADDRESS_PRIMARY, '100 PAYER WAY', 'ALBANY', 'NY', '12207'],
                [self::SECONDARY, 'SECONDARY PAYER', 'SP002', self::ADDRESS_SECONDARY, '200 OTHER RD', 'BOSTON', 'MA', '02110'],
            ] as [$id, $name, $cmsId, $addressId, $street, $city, $state, $zip]
        ) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO insurance_companies (id, name, cms_id, ins_type_code) VALUES (?, ?, ?, 2)",
                [$id, $name, $cmsId]
            );
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO addresses (id, line1, city, state, zip, foreign_id) VALUES (?, ?, ?, ?, ?, ?)",
                [$addressId, $street, $city, $state, $zip, $id]
            );
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, street, city, state, postal_code, date) " .
            "VALUES (?, ?, 'JANE', 'TESTPATIENT', '1950-01-01', 'Female', '5 ELM ST', 'TEST CITY', 'CA', '90210', NOW())",
            [self::PID, (string) self::PID]
        );
        foreach ([['primary', self::PRIMARY, 'TEST123'], ['secondary', self::SECONDARY, 'SEC456']] as [$type, $provider, $policy]) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO insurance_data (pid, type, provider, policy_number, date, subscriber_relationship, " .
                "subscriber_fname, subscriber_lname, subscriber_DOB, subscriber_sex, subscriber_street, subscriber_city, " .
                "subscriber_state, subscriber_postal_code) " .
                "VALUES (?, ?, ?, ?, '2020-01-01', 'self', 'JANE', 'TESTPATIENT', '1950-01-01', 'Female', '5 ELM ST', " .
                "'TEST CITY', 'CA', '90210')",
                [self::PID, $type, $provider, $policy]
            );
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-01', 'test', ?, ?, 1, 21)",
            [self::PID, self::ENC, self::FACILITY, self::FACILITY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC, self::PRIMARY, self::PID, self::ENC, self::PRIMARY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO x12_partners (id, name, x12_sender_id, x12_receiver_id, processing_format) " .
            "VALUES (?, 'TEST PARTNER', 'SENDER', 'RECEIVER', 'standard')",
            [self::PARTNER]
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testGenerateX12837IUsesSelectedPayerWithoutChangingStoredBillingPayer(): void
    {
        $log = '';
        $ub04id = array_fill(0, 428, '');
        $edi = X125010837I::generateX12837I(
            self::PID,
            self::ENC,
            self::PARTNER,
            $log,
            $ub04id,
            (string) self::SECONDARY
        );
        $this->assertIsString($edi);

        $this->assertStringContainsString('SBR*S*', $edi);
        $this->assertStringContainsString('NM1*PR*2*SECONDARY PAYER*', $edi);

        $storedPayer = QueryUtils::fetchSingleValue(
            "SELECT payer_id FROM billing WHERE pid = ? AND encounter = ? AND code_type = 'CPT4' LIMIT 1",
            'payer_id',
            [self::PID, self::ENC]
        );
        $this->assertSame(self::PRIMARY, is_numeric($storedPayer) ? (int) $storedPayer : null);
    }

    public function testUb04ArrayUsesSelectedPayerAndIgnoresCachedClaimForAnotherPayer(): void
    {
        $cwd = getcwd();
        $fileroot = OEGlobalsBag::getInstance()->getString('fileroot');
        chdir($fileroot . '/interface/billing');
        try {
            require_once $fileroot . '/interface/billing/ub04_dispose.php';
        } finally {
            if ($cwd !== false) {
                chdir($cwd);
            }
        }

        // Seed a prior submitted_claim for PRIMARY so exist_ub04_claim() would reuse it if it ignored payerId.
        $cached = array_fill(0, 428, '');
        $cached[283] = 'PRIMARY PAYER';
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO claims (patient_id, encounter_id, version, payer_id, status, payer_type, bill_process, bill_time, process_time, process_file, target, x12_partner_id, submitted_claim) " .
            "VALUES (?, ?, 1, ?, 2, 1, 2, NOW(), NOW(), '', '', ?, ?)",
            [self::PID, self::ENC, self::PRIMARY, self::PARTNER, json_encode($cached)]
        );

        $log = '';
        $ub04 = get_ub04_array(self::PID, self::ENC, $log, (string) self::SECONDARY);
        $this->assertIsArray($ub04);
        $this->assertSame('SECONDARY PAYER', $ub04[283] ?? null);
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM claims WHERE patient_id = ? AND encounter_id = ?', [self::PID, self::ENC]);
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ? AND encounter = ?', [self::PID, self::ENC]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ? AND encounter = ?', [self::PID, self::ENC]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM addresses WHERE id IN (?, ?)', [self::ADDRESS_PRIMARY, self::ADDRESS_SECONDARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id IN (?, ?)', [self::PRIMARY, self::SECONDARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM facility WHERE id = ?', [self::FACILITY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::PARTNER]);
    }
}
