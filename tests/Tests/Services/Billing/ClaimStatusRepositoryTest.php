<?php

/**
 * Database tests for ClaimStatusRepository: which payer, policy, partner and
 * billing facility an encounter's claim status request is built from
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class ClaimStatusRepositoryTest extends TestCase
{
    private const PID = 99990061;
    private const ENC = 99990161;
    private const PRIMARY = 99990071;
    private const SECONDARY = 99990072;
    private const ELIGIBILITY_PARTNER = 99990081;
    private const CLAIMS_PARTNER = 99990082;
    private const FACILITY_NAME = 'test-fixture Claim Status Clinic';

    private int $facilityId;
    private ClaimStatusRepository $repository;

    protected function setUp(): void
    {
        $this->cleanUp();
        $this->repository = new ClaimStatusRepository(ServiceContainer::getCrypto());

        $this->facilityId = QueryUtils::sqlInsert(
            "INSERT INTO facility (name, federal_ein, facility_npi, billing_location) VALUES (?, '12-3456789', '1234567893', 1)",
            [self::FACILITY_NAME]
        );
        $this->insert(
            'INSERT INTO x12_partners (id, name, x12_token_endpoint, x12_claim_status_endpoint, x12_client_id, x12_client_secret) ' .
            'VALUES (?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?)',
            [
                self::ELIGIBILITY_PARTNER, 'TEST REAL-TIME', 'https://rt.example.com/token', 'https://rt.example.com/status', 'rt-id',
                ServiceContainer::getCrypto()->encryptForDatabase('rt-secret'),
                self::CLAIMS_PARTNER, 'TEST CLAIMS', 'https://claims.example.com/token', 'https://claims.example.com/status', 'cl-id',
                'saved-before-encryption',
            ]
        );
        $this->insert(
            'INSERT INTO insurance_companies (id, name, cms_id, eligibility_id, x12_default_partner_id, x12_default_eligibility_id) ' .
            'VALUES (?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?)',
            [
                self::PRIMARY, 'TEST PRIMARY PAYER', 'TP001', 'TPRT1', self::CLAIMS_PARTNER, self::ELIGIBILITY_PARTNER,
                self::SECONDARY, 'TEST SECONDARY PAYER', 'TS002', null, self::CLAIMS_PARTNER, null,
            ]
        );
        $this->insert(
            "INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, 'JILL', 'TESTPATIENT', '2015-06-01', 'Female', NOW())",
            [self::PID, (string) self::PID]
        );
        $this->insert(
            'INSERT INTO insurance_data (pid, type, provider, policy_number, group_number, date, date_end, subscriber_relationship, ' .
            'subscriber_fname, subscriber_lname, subscriber_DOB, subscriber_sex) VALUES ' .
            "(?, 'primary', ?, 'OLD999', '', '2020-01-01', '2025-12-31', 'self', 'JILL', 'TESTPATIENT', '2015-06-01', 'Female'), " .
            "(?, 'primary', ?, 'PRI123', 'GRP1', '2026-01-01', NULL, 'self', 'JILL', 'TESTPATIENT', '2015-06-01', 'Female'), " .
            "(?, 'secondary', ?, 'SEC456', 'N/A', '2026-01-01', NULL, 'child', 'JOHN', 'TESTPARENT', '1985-03-04', 'Male')",
            [self::PID, self::PRIMARY, self::PID, self::PRIMARY, self::PID, self::SECONDARY]
        );
        $this->addEncounter(lastLevelClosed: 0, billingFacility: $this->facilityId);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testFirstOpenLevelUsesThePolicyInForceAndTheEligibilityPartner(): void
    {
        $target = $this->repository->forEncounter(self::ENC);

        self::assertSame(1, $target->payerLevel);
        self::assertSame('TEST PRIMARY PAYER', $target->payerName);
        self::assertSame('https://rt.example.com/token', $target->partner->tokenEndpoint);
        self::assertSame('https://rt.example.com/status', $target->partner->claimStatusEndpoint);
        self::assertSame('rt-id', $target->partner->clientId);
        self::assertSame('rt-secret', $target->partner->clientSecret);

        $inquiry = $target->inquiry;
        self::assertSame('TPRT1', $inquiry->tradingPartnerServiceId);
        self::assertSame('PRI123', $inquiry->memberId);
        self::assertSame('GRP1', $inquiry->groupNumber);
        self::assertSame(self::FACILITY_NAME, $inquiry->providerOrganizationName);
        self::assertSame('123456789', $inquiry->providerTaxId);
        self::assertSame('1234567893', $inquiry->providerNpi);
        self::assertSame('2026-09-01', $inquiry->dateOfService->format('Y-m-d'));
        self::assertNull($inquiry->dependent);
        self::assertMatchesRegularExpression('/^\d{9}$/', $inquiry->controlNumber);
        self::assertNotSame($inquiry->controlNumber, $inquiry->trackingNumber);
    }

    public function testAfterThePrimaryClosesTheSecondaryIsAskedAboutTheDependent(): void
    {
        $this->resetEncounter(lastLevelClosed: 1);

        $target = $this->repository->forEncounter(self::ENC);

        self::assertSame(2, $target->payerLevel);
        self::assertSame('TEST SECONDARY PAYER', $target->payerName);
        // No eligibility partner: the claims partner, with a secret stored before encryption.
        self::assertSame('https://claims.example.com/status', $target->partner->claimStatusEndpoint);
        self::assertSame('saved-before-encryption', $target->partner->clientSecret);
        self::assertSame('TS002', $target->inquiry->tradingPartnerServiceId);
        self::assertSame('SEC456', $target->inquiry->memberId);
        self::assertNull($target->inquiry->groupNumber);
        self::assertSame('JOHN', $target->inquiry->subscriber->firstName);
        self::assertSame('JILL', $target->inquiry->dependent?->firstName);
    }

    public function testPayerLevelCanBeChosen(): void
    {
        $this->resetEncounter(lastLevelClosed: 2);

        self::assertSame('TEST PRIMARY PAYER', $this->repository->forEncounter(self::ENC, 1)->payerName);
    }

    public function testEncounterWithEveryLevelClosedNeedsAPayerLevel(): void
    {
        $this->resetEncounter(lastLevelClosed: 3);

        $this->expectException(ClaimStatusException::class);
        $this->expectExceptionMessage('Every insurance level of this encounter is closed; choose a payer to check');

        $this->repository->forEncounter(self::ENC);
    }

    public function testLevelWithNoPolicyIsNamed(): void
    {
        $this->expectExceptionMessage('The patient has no tertiary insurance on the date of service');

        $this->repository->forEncounter(self::ENC, 3);
    }

    public function testUnknownEncounterIsNamed(): void
    {
        $this->expectExceptionMessage('Encounter 99990999 was not found');

        $this->repository->forEncounter(99990999);
    }

    public function testEncounterOfAnotherPatientIsNotFound(): void
    {
        self::assertSame('PRI123', $this->repository->forEncounter(self::ENC, null, self::PID)->inquiry->memberId);

        $this->expectExceptionMessage('Encounter ' . self::ENC . ' was not found');

        $this->repository->forEncounter(self::ENC, null, self::PID + 1);
    }

    public function testPartnerWithBothEndpointsIsSetUpForClaimStatus(): void
    {
        self::assertTrue($this->repository->hasClaimStatusPartner());
    }

    public function testEncounterWithoutABillingFacilityUsesABillingLocation(): void
    {
        $this->resetEncounter(lastLevelClosed: 0, billingFacility: 0);

        $expected = QueryUtils::fetchSingleValue(
            'SELECT name FROM facility WHERE billing_location = 1 ORDER BY id DESC LIMIT 1',
            'name'
        );

        self::assertSame($expected, $this->repository->forEncounter(self::ENC)->inquiry->providerOrganizationName);
    }

    private function addEncounter(int $lastLevelClosed, int $billingFacility): void
    {
        $this->insert(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, last_level_closed) " .
            "VALUES (?, ?, '2026-09-01 10:00:00', 'test', ?, ?, ?)",
            [self::PID, self::ENC, $this->facilityId, $billingFacility, $lastLevelClosed]
        );
    }

    private function resetEncounter(int $lastLevelClosed, ?int $billingFacility = null): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        $this->addEncounter($lastLevelClosed, $billingFacility ?? $this->facilityId);
    }

    /**
     * @param list<int|string|null> $binds
     */
    private function insert(string $sql, array $binds): void
    {
        QueryUtils::sqlStatementThrowException($sql, $binds);
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM insurance_companies WHERE id IN (?, ?)',
            [self::PRIMARY, self::SECONDARY]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM x12_partners WHERE id IN (?, ?)',
            [self::ELIGIBILITY_PARTNER, self::CLAIMS_PARTNER]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM facility WHERE name = ?', [self::FACILITY_NAME]);
    }
}
