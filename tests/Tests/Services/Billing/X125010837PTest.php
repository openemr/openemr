<?php

/**
 * Database-backed coverage of 837P output, including a direct multi-claim transaction with changing
 * billing facilities, payer loops, the transaction envelope, claims, and service lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingLogger;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12Direct;
use OpenEMR\Billing\X125010837P;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\PatientPresentationField;
use OpenEMR\Events\Billing\ProfessionalClaimPresentationEvent;
use OpenEMR\Events\Billing\SubscriberPresentationField;
use OpenEMR\Events\Billing\SubscriberTextOverride;
use PHPUnit\Framework\TestCase;

final class X125010837PTest extends TestCase
{
    private const PID = 99990081;
    private const ENC = 99990181;
    private const ENC_2 = 99990182;
    private const ENC_3 = 99990183;
    private const ENC_4 = 99990184;
    private const PRIMARY = 99990281;
    private const SECONDARY = 99990282;
    private const FACILITY = 99990381;
    private const FACILITY_2 = 99990382;
    private const PARTNER = 99990481;
    private const ADDRESS_PRIMARY = 99990581;
    private const ADDRESS_SECONDARY = 99990582;
    private const SESSION = 99990681;
    private const ORDERER = 99990781;
    private const REFERRER = 99990782;
    private const LINE_PROVIDER = 99990783;
    /** A second procedure on the claim, for a line with a provider of its own. */
    private const SECOND_CODE = '99214';
    private const OTHER_SESSION = 99990682;
    /** A HCPCS code no code set has, for a reporting-only line. */
    private const MEASURE_CODE = 'G9T81';
    private const LAB_CODE_CPT = 'T0082';
    private const LAB_CODE_HCPCS = 'G9T82';
    private const MSP_TYPE_LOG = '*** Medicare is not the primary payer and its Secondary Medicare Type is empty.';

    /** What the last generate() call wrote to the billing log. */
    private string $log = '';

    /** The 837P text of the last generate() call, as written. */
    private string $raw = '';

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO facility (id, name, street, city, state, postal_code, phone, attn, federal_ein, facility_npi, pos_code, " .
            "billing_location, accepts_assignment) " .
            "VALUES (?, 'TEST CLINIC', '1 MAIN ST', 'TEST CITY', 'CA', '90210', '2025550100', 'BILLING', '123456789', '1234567893', '11', 1, 1)",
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
            "VALUES (?, ?, '2026-09-01', 'test', ?, ?, 1, 11)",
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

    public function testOtherSubscriberUsesItsOwnGroupNumberAndName(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE insurance_data SET subscriber_employer = CASE type WHEN 'primary' THEN 'FIRST GROUP' ELSE 'SECOND GROUP' END,
                group_number = CASE type WHEN 'primary' THEN 'FIRST123' ELSE '' END WHERE pid = ?",
            [self::PID]
        );
        $this->postThePrimarysPayment();
        foreach ([self::PRIMARY, self::SECONDARY] as $billedPayer) {
            [$segments] = $this->generate($billedPayer);
            $other = $this->elements($segments, 'SBR')[1];
            self::assertSame($billedPayer === self::PRIMARY ? ['', 'SECOND GROUP'] : ['FIRST123', ''], array_slice($other, 3, 2));
        }
    }

    public function testThePrimaryClaimIsAWellFormedTransaction(): void
    {
        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame(['CLM', self::PID . '-' . self::ENC, '100.00'], array_slice($this->elements($segments, 'CLM')[0], 0, 3));
        $this->assertSame(['SV1', 'HC:99213', '100.00', 'UN', '1'], array_slice($this->elements($segments, 'SV1')[0], 0, 5));
        $this->assertSame(['HI', 'ABK:I10'], $this->elements($segments, 'HI')[0]);
    }

    public function testDirectClaimsUseBillingProviderLoopsForFacilitiesABBA(): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO facility (id, name, street, city, state, postal_code, phone, attn, federal_ein, facility_npi, pos_code, " .
            "billing_location, accepts_assignment) " .
            "VALUES (?, 'SECOND BILLING ENTITY', '2 MAIN ST', 'SECOND CITY', 'NY', '10001', '2125550100', 'BILLING', '987654321', '1679576722', '11', 1, 1)",
            [self::FACILITY_2]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-02', 'test', ?, ?, 1, 11)",
            [self::PID, self::ENC_2, self::FACILITY, self::FACILITY_2]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC_2, self::PRIMARY, self::PID, self::ENC_2, self::PRIMARY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-03', 'test', ?, ?, 1, 11)",
            [self::PID, self::ENC_3, self::FACILITY, self::FACILITY_2]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC_3, self::PRIMARY, self::PID, self::ENC_3, self::PRIMARY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-04', 'test', ?, ?, 1, 11)",
            [self::PID, self::ENC_4, self::FACILITY, self::FACILITY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC_4, self::PRIMARY, self::PID, self::ENC_4, self::PRIMARY]
        );

        $globals = OEGlobalsBag::getInstance();
        $previousDirectMode = $globals->getBoolean('gen_x12_based_on_ins_co');
        $claims = [
            new BillingClaim(
                self::PID . '-' . self::ENC,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
            new BillingClaim(
                self::PID . '-' . self::ENC_2,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
            new BillingClaim(
                self::PID . '-' . self::ENC_3,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
            new BillingClaim(
                self::PID . '-' . self::ENC_4,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
        ];
        $generator = new class('validate') extends GeneratorX12Direct {
            public function processClaim(BillingClaim $claim): string
            {
                return $this->updateBatchFile($claim)->getBatContent();
            }
        };
        $generator->setLogger($this->createMock(BillingLogger::class));
        $batch = '';
        $globals->set('gen_x12_based_on_ins_co', true);
        try {
            $generator->setup(['claims' => $claims]);
            $generator->processClaim($claims[0]);
            $generator->processClaim($claims[1]);
            $generator->processClaim($claims[2]);
            $batch = $generator->processClaim($claims[3]);
        } finally {
            $globals->set('gen_x12_based_on_ins_co', $previousDirectMode);
        }

        $segments = array_values(array_filter(
            array_map(trim(...), explode('~', $batch)),
            static fn(string $segment): bool => $segment !== ''
        ));
        $this->assertTransactionIsWellFormed($segments, count($segments));
        $this->assertSame(['HL', '1', '', '20', '1'], $this->elements($segments, 'HL')[0]);
        $this->assertSame(['HL', '2', '1', '22', '0'], $this->elements($segments, 'HL')[1]);
        $this->assertSame(['HL', '3', '', '20', '1'], $this->elements($segments, 'HL')[2]);
        $this->assertSame(['HL', '4', '3', '22', '0'], $this->elements($segments, 'HL')[3]);
        $this->assertSame(['HL', '5', '3', '22', '0'], $this->elements($segments, 'HL')[4]);
        $this->assertSame(['HL', '6', '', '20', '1'], $this->elements($segments, 'HL')[5]);
        $this->assertSame(['HL', '7', '6', '22', '0'], $this->elements($segments, 'HL')[6]);
        $this->assertCount(3, array_filter($segments, static fn(string $segment): bool => str_starts_with($segment, 'NM1*85*')));
        $this->assertContains('NM1*85*2*SECOND BILLING ENTITY*****XX*1679576722', $segments);
        $this->assertContains('N4*SECOND CITY*NY*10001', $segments);
        $this->assertContains('REF*EI*987654321', $segments);
    }

    public function testDirectClaimWithDependentSubscriberAddsPatientLoopBeforeBillingFacilityChange(): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO facility (id, name, street, city, state, postal_code, phone, attn, federal_ein, facility_npi, pos_code, " .
            "billing_location, accepts_assignment) " .
            "VALUES (?, 'SECOND BILLING ENTITY', '2 MAIN ST', 'SECOND CITY', 'NY', '10001', '2125550100', 'BILLING', '987654321', '1679576722', '11', 1, 1)",
            [self::FACILITY_2]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-02', 'test', ?, ?, 1, 11)",
            [self::PID, self::ENC_2, self::FACILITY, self::FACILITY_2]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC_2, self::PRIMARY, self::PID, self::ENC_2, self::PRIMARY]
        );

        QueryUtils::sqlStatementThrowException(
            "UPDATE insurance_data SET subscriber_relationship = 'spouse' WHERE pid = ? AND type = 'primary'",
            [self::PID]
        );
        $claims = [
            new BillingClaim(
                self::PID . '-' . self::ENC,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
            new BillingClaim(
                self::PID . '-' . self::ENC_2,
                ['partner' => (string) self::PARTNER, 'payer' => 'P' . self::PRIMARY],
                'validate'
            ),
        ];
        $generator = new class('validate') extends GeneratorX12Direct {
            public function processClaim(BillingClaim $claim): string
            {
                return $this->updateBatchFile($claim)->getBatContent();
            }
        };
        $generator->setLogger($this->createMock(BillingLogger::class));

        $globals = OEGlobalsBag::getInstance();
        $previousDirectMode = $globals->getBoolean('gen_x12_based_on_ins_co');
        $globals->set('gen_x12_based_on_ins_co', true);
        $batch = '';
        try {
            $generator->setup(['claims' => $claims]);
            $batch = $generator->processClaim($claims[0]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE insurance_data SET subscriber_relationship = 'self' WHERE pid = ? AND type = 'primary'",
                [self::PID]
            );
            $batch = $generator->processClaim($claims[1]);
        } finally {
            $globals->set('gen_x12_based_on_ins_co', $previousDirectMode);
        }

        $segments = array_values(array_filter(
            array_map(trim(...), explode('~', $batch)),
            static fn(string $segment): bool => $segment !== ''
        ));
        $this->assertTransactionIsWellFormed($segments, count($segments));
        $this->assertSame(['HL', '1', '', '20', '1'], $this->elements($segments, 'HL')[0]);
        $this->assertSame(['HL', '2', '1', '22', '1'], $this->elements($segments, 'HL')[1]);
        $this->assertSame(['HL', '3', '2', '23', '0'], $this->elements($segments, 'HL')[2]);
        $this->assertSame(['HL', '4', '', '20', '1'], $this->elements($segments, 'HL')[3]);
        $this->assertSame(['HL', '5', '4', '22', '0'], $this->elements($segments, 'HL')[4]);
        $this->assertContains('PAT*01', $segments);
    }

    public function testAThirdPartySubmitterIdHasNoTrailingSpaces(): void
    {
        // A billing facility filing under an SSN, with a submitter name on the X12 partner, names
        // that submitter in loop 1000A with the partner's sender ID. The ISA carries the ID padded
        // to 15 characters; NM109 must not, or the receiver's 999 rejects the file (IK4*9*67*6).
        $globals = OEGlobalsBag::getInstance();
        $before = $globals->getBoolean('gen_x12_based_on_ins_co');
        $globals->set('gen_x12_based_on_ins_co', true);
        try {
            QueryUtils::sqlStatementThrowException("UPDATE facility SET tax_id_type = 'SY' WHERE id = ?", [self::FACILITY]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE x12_partners SET x12_submitter_name = 'TEST BILLING SERVICE' WHERE id = ?",
                [self::PARTNER]
            );
            $this->generate();
        } finally {
            $globals->set('gen_x12_based_on_ins_co', $before);
        }

        $this->assertStringContainsString("NM1*41*2*TEST BILLING SERVICE*****46*SENDER~", $this->raw);
        // The interchange header is fixed width: ISA06 and ISA08 are still padded to 15 characters.
        $this->assertStringContainsString('*ZZ*SENDER         *', $this->raw);
        $this->assertStringContainsString('*RECEIVER       *', $this->raw);
    }

    public function testTheClaimLogNamesTheClaimByPatientAndEncounter(): void
    {
        $this->generate();

        // The billing log names an 837P claim the way it names a HCFA or 837I claim: pid-encounter, then the patient.
        $this->assertStringStartsWith(
            'Generating 837P claim ' . self::PID . '-' . self::ENC . ' for JANE  TESTPATIENT on ',
            $this->log
        );
    }

    public function testTheServiceLineCarriesItsBillingIdAsTheLineItemControlNumber(): void
    {
        $billingId = QueryUtils::fetchSingleValue(
            "SELECT id FROM billing WHERE pid = ? AND encounter = ? AND code = '99213'",
            'id',
            [self::PID, self::ENC]
        );
        $this->assertIsNumeric($billingId);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        // Loop 2400: the REF follows the service date.
        $this->assertSame(
            ['DTP*472*D8*20260901', 'REF*6R*' . $billingId],
            $this->loopAfter($segments, 'DTP*472*', 2)
        );
        $this->assertCount(1, $this->elements($segments, 'REF*6R'), 'one control number for the one service line');
    }

    public function testTheLineItemControlNumberComesBeforeTheLineNote(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE billing SET notecodes = 'LINE NOTE' WHERE pid = ? AND encounter = ? AND code = '99213'",
            [self::PID, self::ENC]
        );

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame(
            $this->position($segments, 'REF*6R*') + 1,
            $this->position($segments, 'NTE*ADD*'),
            'loop 2400 lists its REF segments before its NTE'
        );
    }

    public function testAPrimaryClaimNamesThePayerIn2010BBAndTheSecondaryIn2330B(): void
    {
        [$segments] = $this->generate();

        // 2010BB: the payer billed.
        $this->assertSame(
            ['NM1*PR*2*PRIMARY PAYER*****PI*PP001', 'N3*100 PAYER WAY', 'N4*ALBANY*NY*12207'],
            $this->loopAfter($segments, 'NM1*PR*2*PRIMARY PAYER*', 3)
        );
        // 2330B: the secondary, as the other payer, after its subscriber (2330A).
        $this->assertSame(
            ['NM1*PR*2*SECONDARY PAYER*****PI*SP002', 'N3*200 OTHER RD', 'N4*BOSTON*MA*02110'],
            $this->loopAfter($segments, 'NM1*PR*2*SECONDARY PAYER*', 3)
        );
        $this->assertLessThan(
            $this->position($segments, 'NM1*PR*2*SECONDARY PAYER*'),
            $this->position($segments, 'NM1*PR*2*PRIMARY PAYER*'),
            'the payer billed (2010BB) comes before the other payer (2330B)'
        );
        $this->assertSame(['SBR', 'P'], array_slice($this->elements($segments, 'SBR')[0], 0, 2));
        $this->assertSame(['SBR', 'S'], array_slice($this->elements($segments, 'SBR')[1], 0, 2));
    }

    public function testASecondaryClaimNamesTheOtherPayerWithItsAddressInLoop2330B(): void
    {
        $this->postThePrimarysPayment();

        [$segments, $edicount] = $this->generate(self::SECONDARY);

        $this->assertTransactionIsWellFormed($segments, $edicount);
        // 2010BB is now the secondary, the payer billed.
        $this->assertSame(
            ['NM1*PR*2*SECONDARY PAYER*****PI*SP002', 'N3*200 OTHER RD', 'N4*BOSTON*MA*02110'],
            $this->loopAfter($segments, 'NM1*PR*2*SECONDARY PAYER*', 3)
        );
        // 2330B: the primary, as the other payer.
        $this->assertSame(
            ['NM1*PR*2*PRIMARY PAYER*****PI*PP001', 'N3*100 PAYER WAY', 'N4*ALBANY*NY*12207'],
            $this->loopAfter($segments, 'NM1*PR*2*PRIMARY PAYER*', 3)
        );
        $this->assertLessThan(
            $this->position($segments, 'NM1*PR*2*PRIMARY PAYER*'),
            $this->position($segments, 'NM1*PR*2*SECONDARY PAYER*'),
            'the payer billed (2010BB) comes before the other payer (2330B)'
        );
        // 2000B is the secondary's subscriber, 2320 the primary's.
        $this->assertSame(['SBR', 'S'], array_slice($this->elements($segments, 'SBR')[0], 0, 2));
        $this->assertSame(['SBR', 'P'], array_slice($this->elements($segments, 'SBR')[1], 0, 2));
        // 2320 (from the primary's SBR to the other payer's NM1): what the primary paid on the claim.
        $loop2320 = array_slice(
            $segments,
            $this->position($segments, 'SBR*P*'),
            $this->position($segments, 'NM1*PR*2*PRIMARY PAYER*') - $this->position($segments, 'SBR*P*')
        );
        $this->assertContains('AMT*D*60.00', $loop2320);
        // 2430, right after the line's SVD: what the primary paid on the line, its write-off, and
        // what is left to the patient (100.00 - 60.00 - 20.00, sent as coinsurance).
        $this->assertSame(
            ['SVD*PP001*60.00*HC:99213**1', 'CAS*CO*45*20.00', 'CAS*PR*2*20.00', 'DTP*573*D8*20260915'],
            $this->loopAfter($segments, 'SVD*', 4)
        );
        $this->assertCount(2, $this->elements($segments, 'CAS'), 'no CAS outside loop 2430');
    }

    public function testAMedicareSecondaryClaimWithoutItsTypeIsLogged(): void
    {
        // Both test payers are Medicare Part B (ins_type_code 2); neither policy has a type.
        $this->postThePrimarysPayment();
        [$segments] = $this->generate(self::SECONDARY);

        // 2000B: the SBR05 a payer other than primary requires goes out empty.
        $this->assertSame(['SBR', 'S', '18', '', '', ''], array_slice($this->elements($segments, 'SBR')[0], 0, 6));
        $this->assertStringContainsString(self::MSP_TYPE_LOG, $this->log);
    }

    public function testAMedicareSecondaryClaimWithItsTypeSendsItAndIsNotLogged(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE insurance_data SET policy_type = '12' WHERE pid = ? AND type = 'secondary'",
            [self::PID]
        );

        $this->postThePrimarysPayment();
        [$segments] = $this->generate(self::SECONDARY);

        $this->assertSame('12', $this->elements($segments, 'SBR')[0][5]);
        $this->assertStringNotContainsString(self::MSP_TYPE_LOG, $this->log);
    }

    public function testAPrimaryClaimLogsAMedicareSecondaryWithoutItsTypeInLoop2320(): void
    {
        // Billing the primary: the secondary is the other subscriber (2320), and its SBR05 is empty too.
        [$segments] = $this->generate();

        $this->assertSame(['SBR', 'S'], array_slice($this->elements($segments, 'SBR')[1], 0, 2));
        $this->assertSame('', $this->elements($segments, 'SBR')[1][5]);
        $this->assertStringContainsString(self::MSP_TYPE_LOG, $this->log);
    }

    public function testASecondaryThatIsNotMedicareIsNotLogged(): void
    {
        // ins_type_code 16: commercial insurance (CI).
        QueryUtils::sqlStatementThrowException(
            "UPDATE insurance_companies SET ins_type_code = 16 WHERE id = ?",
            [self::SECONDARY]
        );

        $this->postThePrimarysPayment();
        $this->generate(self::SECONDARY);
        $secondaryLog = $this->log;
        $this->generate();

        $this->assertStringNotContainsString(self::MSP_TYPE_LOG, $secondaryLog);
        $this->assertStringNotContainsString(self::MSP_TYPE_LOG, $this->log);
    }

    public function testAPayerWithoutAnAddressGetsNoN3N4InLoops2010BBAnd2330B(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM addresses WHERE id IN (?, ?)',
            [self::ADDRESS_PRIMARY, self::ADDRESS_SECONDARY]
        );

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        foreach (['NM1*PR*2*PRIMARY PAYER*', 'NM1*PR*2*SECONDARY PAYER*'] as $payerLoop) {
            $next = $segments[$this->position($segments, $payerLoop) + 1];
            $this->assertStringStartsNotWith('N3*', $next, 'no empty N3 after the payer name');
            $this->assertStringStartsNotWith('N4*', $next, 'no empty N4 after the payer name');
        }
        // The biller is told which fields are missing, and that the pair was left out.
        foreach (['payer', 'other insco'] as $who) {
            $this->assertStringContainsString("*** Missing $who street.", $this->log);
            $this->assertStringContainsString("*** Missing $who city.", $this->log);
        }
        $this->assertStringContainsString('*** Payer address is incomplete', $this->log);
        $this->assertStringContainsString('*** Other payer address is incomplete', $this->log);
    }

    public function testAPayerAddressWithABadZipIsLeftOutAndTheZipIsLogged(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE addresses SET zip = '1234' WHERE id = ?",
            [self::ADDRESS_PRIMARY]
        );

        [$segments] = $this->generate();

        $this->assertStringStartsNotWith(
            'N3*',
            $segments[$this->position($segments, 'NM1*PR*2*PRIMARY PAYER*') + 1]
        );
        $this->assertStringContainsString('*** Payer zip is not 5 or 9 digits.', $this->log);
        $this->assertStringNotContainsString('*** Missing payer street.', $this->log);
        // The secondary's address is complete and still goes out.
        $this->assertSame(
            ['NM1*PR*2*SECONDARY PAYER*****PI*SP002', 'N3*200 OTHER RD', 'N4*BOSTON*MA*02110'],
            $this->loopAfter($segments, 'NM1*PR*2*SECONDARY PAYER*', 3)
        );
    }

    public function testAMammogramSendsTheServiceFacilitysCertificationNumber(): void
    {
        $this->setTheFacilitysMammographyNumber(' 123456 ');
        QueryUtils::sqlStatementThrowException(
            "UPDATE billing SET code = '77067' WHERE pid = ? AND encounter = ? AND code = '99213'",
            [self::PID, self::ENC]
        );

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([['REF', 'EW', '123456']], $this->elements($segments, 'REF*EW'));
        // Loop 2300: after the claim (CLM), before its diagnoses (HI).
        $this->assertGreaterThan($this->position($segments, 'CLM*'), $this->position($segments, 'REF*EW*'));
        $this->assertLessThan($this->position($segments, 'HI*'), $this->position($segments, 'REF*EW*'));
    }

    public function testAClaimWithNoMammogramSendsNoCertificationNumber(): void
    {
        $this->setTheFacilitysMammographyNumber('123456');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*EW')));
    }

    public function testAMammogramAtAFacilityWithNoNumberSendsNone(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE billing SET code = '77067' WHERE pid = ? AND encounter = ? AND code = '99213'",
            [self::PID, self::ENC]
        );

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*EW')));
    }

    public function testAMedicareClaimSendsTheBillingFacilitysCliaNumberEvenWithNoLabLine(): void
    {
        // The fixture claim bills 99213, an office visit, to Medicare Part B (type 2): as before, it carries the number.
        $this->setTheFacilitysCliaNumber(' 05D0123456 ');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([['REF', 'X4', '05D0123456']], $this->elements($segments, 'REF*X4'));
        // Loop 2300: after the claim (CLM), before its diagnoses (HI).
        $this->assertGreaterThan($this->position($segments, 'CLM*'), $this->position($segments, 'REF*X4*'));
        $this->assertLessThan($this->position($segments, 'HI*'), $this->position($segments, 'REF*X4*'));
    }

    public function testAClaimToAnotherPayerWithNoLabLineSendsNoCliaNumber(): void
    {
        $this->setThePayersToBlueCross();
        $this->setTheFacilitysCliaNumber('05D0123456');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*X4')));
    }

    public function testListenerFailurePrecedesBillingInBothGenerators(): void
    {
        $second = self::ENC + 1;
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $processor = new class extends BillingProcessor {
            public function __construct()
            {
                $this->post = [];
            }

            /** @param list<BillingClaim> $claims */
            public function run(ProcessingTaskInterface $task, array $claims): void
            {
                $this->processClaims($task, $claims);
            }
        };
        $before = static fn(): array => QueryUtils::fetchRecordsNoLog(
            'SELECT encounter, billed, bill_process, process_file FROM billing WHERE pid = ? ORDER BY id',
            [self::PID]
        );
        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO form_encounter (pid, encounter, date, facility_id, billing_facility, provider_id, pos_code)
                 SELECT pid, ?, date, facility_id, billing_facility, provider_id, pos_code FROM form_encounter WHERE pid = ? AND encounter = ?',
                [$second, self::PID, self::ENC]
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO billing (date, code_type, code, pid, encounter, authorized, provider_id, activity, units, fee, payer_id)
                 SELECT date, code_type, code, pid, ?, authorized, provider_id, activity, units, fee, payer_id FROM billing WHERE pid = ? AND encounter = ?',
                [$second, self::PID, self::ENC]
            );
            $baseline = $before();
            $claims = [];
            foreach ([self::ENC, $second] as $encounter) {
                $claims[] = new BillingClaim(self::PID . '-' . $encounter, ['payer' => 'P' . self::PRIMARY, 'partner' => self::PARTNER], BillingProcessor::NORMAL);
            }
            foreach ([new GeneratorX12(BillingProcessor::NORMAL), new GeneratorX12Direct(BillingProcessor::NORMAL)] as $task) {
                $calls = 0;
                $listener = static function () use (&$calls, $before, $baseline): void {
                    if (++$calls === 2) {
                        self::assertSame($baseline, $before());
                        throw new \RuntimeException('Synthetic listener failure');
                    }
                };
                $task->setLogger($this->createStub(BillingLogger::class));
                $dispatcher->addListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $listener);
                try {
                    $processor->run($task, $claims);
                    self::fail('Expected the second claim to stop batch generation');
                } catch (\RuntimeException $e) {
                    self::assertSame('Synthetic listener failure', $e->getMessage());
                } finally {
                    $dispatcher->removeListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $listener);
                }
                self::assertSame(2, $calls);
                self::assertSame($baseline, $before());
                self::assertSame([], QueryUtils::fetchRecordsNoLog('SELECT version FROM claims WHERE patient_id = ? AND encounter_id IN (?, ?)', [self::PID, self::ENC, $second]));
            }
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM claims WHERE patient_id = ? AND encounter_id IN (?, ?)', [self::PID, self::ENC, $second]);
            QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ? AND encounter = ?', [self::PID, $second]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ? AND encounter = ?', [self::PID, $second]);
        }
    }

    public function testValidationRendersTheCombinedPresentationOfTwoListeners(): void
    {
        $claim = new BillingClaim(self::PID . '-' . self::ENC, ['payer' => 'P' . self::PRIMARY, 'partner' => self::PARTNER], 'validate');
        $generator = new class ('validate') extends GeneratorX12 {
            public function output(): string
            {
                return $this->batch->getBatContent();
            }
        };
        $generator->setLogger($this->createStub(BillingLogger::class));
        QueryUtils::sqlStatementThrowException("UPDATE insurance_data SET subscriber_relationship = 'spouse' WHERE pid = ?", [self::PID]);
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $first = static fn(ProfessionalClaimPresentationEvent $event) => $event->setPatientText(PatientPresentationField::FirstName, 'FIRST');
        $second = static function (ProfessionalClaimPresentationEvent $event): void {
            self::assertSame('FIRST', $event->patientText(PatientPresentationField::FirstName));
            $event->setPatientText(PatientPresentationField::FirstName, 'FINAL');
        };
        $dispatcher->addListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $first, 1);
        $dispatcher->addListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $second);
        try {
            $generator->setup(['claims' => [$claim]]);
            $generator->validateOnly($claim);
            self::assertStringContainsString('NM1*QC*1*TESTPATIENT*FINAL~', $generator->output());
        } finally {
            $dispatcher->removeListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $first);
            $dispatcher->removeListener(ProfessionalClaimPresentationEvent::EVENT_NAME, $second);
        }
    }

    public function testSubscriberTextFollowsTheRenderedPolicyAndOriginalValue(): void
    {
        $policy = QueryUtils::fetchSingleValue(
            "SELECT id FROM insurance_data WHERE pid = ? AND type = 'secondary'",
            'id',
            [self::PID]
        );
        $presentation = new ProfessionalClaimPresentationEvent(self::PID, self::ENC, null);
        self::assertIsNumeric($policy);
        $presentation->setSubscriberText((int) $policy, SubscriberPresentationField::FirstName, SubscriberTextOverride::replace(expected: 'JANE', with: 'OTHERNAME'));
        [$segments] = $this->generate(presentation: $presentation);
        self::assertStringContainsString('*OTHERNAME*', implode('~', $segments));
        QueryUtils::sqlStatementThrowException("UPDATE insurance_data SET subscriber_fname = 'NEWNAME' WHERE id = ?", [$policy]);
        [$segments] = $this->generate(presentation: $presentation);
        self::assertStringNotContainsString('OTHERNAME', implode('~', $segments));
        self::assertStringContainsString('Skipped subscriber presentation', $this->log);
    }

    public function testAListenerCanChangeTheRenderedSubscriberAndRequestCliaForOneClaim(): void
    {
        $this->setThePayersToBlueCross();
        $this->setTheFacilitysCliaNumber('05D0123456');
        // A distinct billing location must not supply the service facility's certificate.
        $billingFacility = self::FACILITY + 1;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO facility (id, name, domain_identifier, street, city, state, postal_code, facility_npi, federal_ein) SELECT ?, ?, ?, street, city, state, postal_code, facility_npi, federal_ein FROM facility WHERE id = ?',
            [$billingFacility, 'TEST BILLING LOCATION', '99D1234567', self::FACILITY]
        );
        $policyId = QueryUtils::fetchSingleValue(
            "SELECT id FROM insurance_data WHERE pid = ? AND type = 'primary'",
            'id',
            [self::PID]
        );
        $presentation = new ProfessionalClaimPresentationEvent(self::PID, self::ENC, null);
        self::assertIsNumeric($policyId);
        $presentation->setSubscriberText((int) $policyId, SubscriberPresentationField::FirstName, SubscriberTextOverride::replace(expected: 'JANE', with: 'JANET'));
        QueryUtils::sqlStatementThrowException("UPDATE insurance_data SET subscriber_relationship = 'spouse' WHERE id = ?", [$policyId]);
        $presentation->requestCliaNumber();
        $presentation->setPatientText(PatientPresentationField::FirstName, 'OUTGOING');
        try {
            QueryUtils::sqlStatementThrowException(
                'UPDATE form_encounter SET billing_facility = ? WHERE pid = ? AND encounter = ?',
                [$billingFacility, self::PID, self::ENC]
            );
            [$segments, $count] = $this->generate(presentation: $presentation);
            $this->assertTransactionIsWellFormed($segments, $count);
            self::assertStringNotContainsString('OUTGOING', $this->log);
            $this->assertSame('OUTGOING', $this->elements($segments, 'NM1*QC')[0][4]);
            $this->assertSame('JANET', $this->elements($segments, 'NM1*IL')[0][4]);
            $this->assertSame([['REF', 'X4', '05D0123456']], $this->elements($segments, 'REF*X4'));

            $this->setTheFacilitysCliaNumber('');
            [$segments, $count] = $this->generate(presentation: $presentation);
            $this->assertTransactionIsWellFormed($segments, $count);
            $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*X4')));
        } finally {
            QueryUtils::sqlStatementThrowException(
                'UPDATE form_encounter SET billing_facility = ? WHERE pid = ? AND encounter = ?',
                [self::FACILITY, self::PID, self::ENC]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM facility WHERE id = ?', [$billingFacility]);
        }

        $this->setTheFacilitysCliaNumber('05D0123456');
        [$segments, $count] = $this->generate();
        $this->assertTransactionIsWellFormed($segments, $count);
        $this->assertSame('JANE', $this->elements($segments, 'NM1*IL')[0][4]);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*X4')));
    }

    public function testACodeInTheLaboratoryCategorySendsTheCliaNumberToAnotherPayer(): void
    {
        $this->setThePayersToBlueCross();
        $this->setTheFacilitysCliaNumber('05D0123456');
        $this->putTheCodeInTheCategory('CPT4', self::LAB_CODE_CPT);
        $this->setTheClaimsCode(self::LAB_CODE_CPT);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([['REF', 'X4', '05D0123456']], $this->elements($segments, 'REF*X4'));
    }

    public function testAnHcpcsCodeInTheLaboratoryCategorySendsTheCliaNumberToAnotherPayer(): void
    {
        $this->setThePayersToBlueCross();
        $this->setTheFacilitysCliaNumber('05D0123456');
        $this->putTheCodeInTheCategory('HCPCS', self::LAB_CODE_HCPCS);
        $this->setTheClaimsCode(self::LAB_CODE_HCPCS, 'HCPCS');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([['REF', 'X4', '05D0123456']], $this->elements($segments, 'REF*X4'));
    }

    public function testACodeOutsideTheLaboratoryCategorySendsNoCliaNumberToAnotherPayer(): void
    {
        // The code exists but is in another category: the site did not mark it as a laboratory service.
        $this->setThePayersToBlueCross();
        $this->setTheFacilitysCliaNumber('05D0123456');
        $this->putTheCodeInTheCategory('CPT4', self::LAB_CODE_CPT, 'quality_measures');
        $this->setTheClaimsCode(self::LAB_CODE_CPT);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*X4')));
    }

    public function testALaboratoryClaimFromAFacilityWithNoCliaNumberSendsNone(): void
    {
        $this->setThePayersToBlueCross();
        $this->putTheCodeInTheCategory('CPT4', self::LAB_CODE_CPT);
        $this->setTheClaimsCode(self::LAB_CODE_CPT);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*X4')));
    }

    private function setThePayersToBlueCross(): void
    {
        // Insurance type 6 (Blue Cross Blue Shield) is not Medicare Part B (type 2).
        QueryUtils::sqlStatementThrowException(
            'UPDATE insurance_companies SET ins_type_code = 6 WHERE id IN (?, ?)',
            [self::PRIMARY, self::SECONDARY]
        );
    }

    private function putTheCodeInTheCategory(string $codeType, string $code, string $category = 'laboratory'): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO codes (code_text, code, code_type, superbill, active) '
            . 'SELECT ?, ?, ct_id, ?, 1 FROM code_types WHERE ct_key = ?',
            ['Test laboratory code', $code, $category, $codeType]
        );
    }

    private function setTheClaimsCode(string $code, string $codeType = 'CPT4'): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE billing SET code = ?, code_type = ? WHERE pid = ? AND encounter = ? AND code = '99213'",
            [$code, $codeType, self::PID, self::ENC]
        );
    }

    private function setTheFacilitysCliaNumber(string $number): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE facility SET domain_identifier = ? WHERE id = ?',
            [$number, self::FACILITY]
        );
    }

    public function testAnEmploymentRelatedClaimNamesItsAttachmentByTheClaimId(): void
    {
        $this->markTheEncounterEmploymentRelated();

        [$segments, $edicount] = $this->generate();

        // The attachment segment is counted like every other: SE01 is checked here.
        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame(['*P*EM'], [substr($segments[$this->position($segments, 'CLM*')], -5)]);
        // Loop 2300: the attachment control number is the claim id of CLM01, so the report can be
        // sent under a number the biller already has.
        $this->assertSame(
            ['PWK', 'OZ', 'EL', '', '', 'AC', self::PID . '-' . self::ENC],
            $this->elements($segments, 'PWK')[0]
        );
        $this->assertGreaterThan($this->position($segments, 'CLM*'), $this->position($segments, 'PWK*'));
        $this->assertLessThan($this->position($segments, 'HI*'), $this->position($segments, 'PWK*'));
    }

    public function testAClaimThatIsNotEmploymentRelatedSendsNoAttachmentSegment(): void
    {
        [$segments] = $this->generate();

        $this->assertSame([], array_values(array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'PWK*'))));
    }

    public function testALineWithNoChargeIsLoggedUnlessItsCodeIsAQualityMeasure(): void
    {
        $this->generate();
        $this->assertStringNotContainsString('has no charges!', $this->log, 'a line with a fee is not logged');

        // A reporting-only code at 0.00: the fee as the billing table returns it.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, "
            . "activity, billed, units, fee, code_text, justify, payer_id) "
            . "VALUES (NOW(), 'HCPCS', ?, ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0.00, 'Test measure', 'ICD10|I10:', ?)",
            [self::MEASURE_CODE, self::PID, self::ENC, self::PRIMARY]
        );

        [$segments, $edicount] = $this->generate();
        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertContains(['SV1', 'HC:' . self::MEASURE_CODE, '0.00', 'UN', '1'], array_map(
            static fn(array $sv1): array => array_slice($sv1, 0, 5),
            $this->elements($segments, 'SV1')
        ));
        $this->assertStringContainsString("*** Procedure '" . self::MEASURE_CODE . "' has no charges!", $this->log);
        $this->assertStringNotContainsString("'99213' has no charges!", $this->log);

        // In the Quality Measures service category the same line is expected to carry no charge.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO codes (code_text, code, code_type, superbill, active) "
            . "SELECT 'Test measure', ?, ct_id, 'quality_measures', 1 FROM code_types WHERE ct_key = 'HCPCS'",
            [self::MEASURE_CODE]
        );

        $this->generate();
        $this->assertStringNotContainsString('has no charges!', $this->log);
    }

    public function testAReplacementClaimSendsThePayersClaimNumberFromItsRemit(): void
    {
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');
        $this->fileMiscBillingOptions(1, '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertStringEndsWith(':B:7', $this->elements($segments, 'CLM')[0][5]);
        $this->assertSame([['REF', 'F8', 'ICN2026090100']], $this->elements($segments, 'REF*F8'));
        // Loop 2300: the REF follows the CLM and comes before the diagnoses.
        $this->assertGreaterThan($this->position($segments, 'CLM*'), $this->position($segments, 'REF*F8*'));
        $this->assertLessThan($this->position($segments, 'HI*'), $this->position($segments, 'REF*F8*'));
    }

    public function testAVoidSendsTheNumberFromThePayersLatestRemit(): void
    {
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICNOLD000001');
        // The payer reprocessed the claim under a new number.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, " .
            "post_user, session_id, pay_amount, adj_amount, memo, account_code, post_date, payer_claim_number) " .
            "VALUES (?, ?, 3, 'CPT4', '99213', '', 1, NOW() + INTERVAL 1 DAY, 1, ?, 0, 0, '', '', '2026-09-30', 'ICNNEW000002')",
            [self::PID, self::ENC, self::SESSION]
        );
        $this->fileMiscBillingOptions(2, '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertStringEndsWith(':B:8', $this->elements($segments, 'CLM')[0][5]);
        $this->assertSame([['REF', 'F8', 'ICNNEW000002']], $this->elements($segments, 'REF*F8'));
    }

    public function testTheNumberOnMiscBillingOptionsWinsOverTheRemits(): void
    {
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');
        $this->fileMiscBillingOptions(1, 'entered 1234');

        [$segments] = $this->generate();

        $this->assertSame([['REF', 'F8', 'ENTERED 1234']], $this->elements($segments, 'REF*F8'));
    }

    public function testAnOriginalClaimSendsNoClaimNumberFromTheRemit(): void
    {
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');

        [$segments] = $this->generate();

        $this->assertStringEndsWith(':B:1', $this->elements($segments, 'CLM')[0][5]);
        $this->assertSame([], array_values(array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*F8*'))));
    }

    public function testAnOriginalClaimToAPayerThatHasPaidIsLogged(): void
    {
        $this->makeThePayersCommercial();
        $this->generate();
        $this->assertStringNotContainsString('has already paid on this encounter', $this->log, 'nothing is paid yet');

        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');

        $this->generate();
        $this->assertStringContainsString(
            'has already paid on this encounter as claim ICN2026090100 and it is going out as an original claim',
            $this->log
        );
    }

    public function testAnOriginalClaimToMedicarePartBThatHasPaidIsNotLogged(): void
    {
        // The test payers are Medicare Part B, which takes no replacement claim.
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');

        $this->generate();
        $this->assertStringNotContainsString('has already paid on this encounter', $this->log);
    }

    public function testAReplacementOrVoidToAPayerThatHasPaidIsNotLogged(): void
    {
        $this->makeThePayersCommercial();
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');
        $this->fileMiscBillingOptions(1, '');

        $this->generate();
        $this->assertStringNotContainsString('has already paid on this encounter', $this->log);
    }

    public function testAClaimToTheSecondaryIsNotLoggedForThePrimarysPayment(): void
    {
        $this->makeThePayersCommercial();
        $this->postThePrimarysPayment();
        $this->setTheRemitsClaimNumber('ICN2026090100');

        $this->generate(self::SECONDARY);
        $this->assertStringNotContainsString('has already paid on this encounter', $this->log);
    }

    /**
     * The test payers are Medicare Part B, which is never warned about: ins_type_code 17 is
     * Commercial Insurance Co. (CI).
     */
    private function makeThePayersCommercial(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE insurance_companies SET ins_type_code = 17 WHERE id IN (?, ?)',
            [self::PRIMARY, self::SECONDARY]
        );
    }

    public function testANumberFromAnotherPayersRemitIsNotSent(): void
    {
        // Posted as the primary's, but under a session for the payer that was primary before.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_session (session_id, payer_id, user_id, reference, check_date, deposit_date, pay_total, " .
            "payment_type, adjustment_code, post_to_date, patient_id, payment_method) " .
            "VALUES (?, ?, 1, 'OTHERERA', '2026-09-15', '2026-09-15', 0, 'insurance', 'insurance_payment', " .
            "'2026-09-15', ?, 'electronic')",
            [self::OTHER_SESSION, self::SECONDARY, self::PID]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, " .
            "post_user, session_id, pay_amount, adj_amount, memo, account_code, post_date, payer_claim_number) " .
            "VALUES (?, ?, 1, 'CPT4', '99213', '', 1, NOW(), 1, ?, 0, 100.00, 'Ins1 adjust code 22', '', '2026-09-15', 'ICNOTHERPAYER')",
            [self::PID, self::ENC, self::OTHER_SESSION]
        );
        $this->fileMiscBillingOptions(1, '');

        [$segments] = $this->generate();

        $this->assertSame([], array_values(array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'REF*F8*'))));
    }

    private function setTheRemitsClaimNumber(string $icn): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE ar_activity SET payer_claim_number = ? WHERE pid = ? AND encounter = ? AND session_id = ?',
            [$icn, self::PID, self::ENC, self::SESSION]
        );
    }

    /**
     * A Misc Billing Options form marking the claim a replacement (1) or void (2).
     */
    private function fileMiscBillingOptions(int $replacementClaim, string $icn): void
    {
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO form_misc_billing_options (date, pid, user, groupname, authorized, activity, ' .
            'replacement_claim, icn_resubmission_number) ' .
            "VALUES (NOW(), ?, 'admin', 'Default', 1, 1, ?, ?)",
            [self::PID, $replacementClaim, $icn]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) '
            . "VALUES (NOW(), ?, 'Misc Billing Options', ?, ?, 'admin', 'Default', 1, 0, 'misc_billing_options')",
            [self::ENC, $formId, self::PID]
        );
    }

    /**
     * A Misc Billing Options form with the hospitalization's from and to dates.
     */
    private function fileHospitalizationDates(string $from, string $to): void
    {
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO form_misc_billing_options (date, pid, user, groupname, authorized, activity, ' .
            'hospitalization_date_from, hospitalization_date_to) ' .
            "VALUES (NOW(), ?, 'admin', 'Default', 1, 1, ?, ?)",
            [self::PID, $from, $to]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) '
            . "VALUES (NOW(), ?, 'Misc Billing Options', ?, ?, 'admin', 'Default', 1, 0, 'misc_billing_options')",
            [self::ENC, $formId, self::PID]
        );
    }

    private function markTheEncounterEmploymentRelated(): void
    {
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO form_misc_billing_options (date, pid, user, groupname, authorized, activity, employment_related) '
            . "VALUES (NOW(), ?, 'admin', 'Default', 1, 1, 1)",
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) '
            . "VALUES (NOW(), ?, 'Misc Billing Options', ?, ?, 'admin', 'Default', 1, 0, 'misc_billing_options')",
            [self::ENC, $formId, self::PID]
        );
    }

    private function setTheFacilitysMammographyNumber(string $number): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE facility SET mammography_cert_number = ? WHERE id = ?',
            [$number, self::FACILITY]
        );
    }

    private function postThePrimarysPayment(): void
    {
        // The primary has paid 60.00 and written off 20.00, as its remit would have posted.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_session (session_id, payer_id, user_id, reference, check_date, deposit_date, pay_total, " .
            "payment_type, adjustment_code, post_to_date, patient_id, payment_method) " .
            "VALUES (?, ?, 1, 'TESTERA', '2026-09-15', '2026-09-15', 60.00, 'insurance', 'insurance_payment', " .
            "'2026-09-15', ?, 'electronic')",
            [self::SESSION, self::PRIMARY, self::PID]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, " .
            "post_user, session_id, pay_amount, adj_amount, memo, account_code, post_date) " .
            "VALUES (?, ?, 1, 'CPT4', '99213', '', 1, NOW(), 1, ?, 60.00, 0, '', 'IPP', '2026-09-15'), " .
            "(?, ?, 2, 'CPT4', '99213', '', 1, NOW(), 1, ?, 0, 20.00, 'Ins1 adjust code 45', '', '2026-09-15')",
            [self::PID, self::ENC, self::SESSION, self::PID, self::ENC, self::SESSION]
        );
    }

    public function testAnOrderingProviderWithNoAddressGetsNoN3N4InLoop2420E(): void
    {
        $this->setTheOrderingProvider('', '', '', '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $ordering = $this->position($segments, 'NM1*DK*1*ORDERER*OLIVE****XX*1234567893');
        // The service line's loop ends with the ordering provider's name: the claim's trailer follows.
        $this->assertStringStartsWith('SE*', $segments[$ordering + 1]);
    }

    public function testAnOrderingProviderWithAnAddressSendsItInLoop2420E(): void
    {
        $this->setTheOrderingProvider('7 ORDER ST', 'RANDOLPH', 'VT', '05060-1234');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame(
            ['NM1*DK*1*ORDERER*OLIVE****XX*1234567893', 'N3*7 ORDER ST', 'N4*RANDOLPH*VT*050601234'],
            $this->loopAfter($segments, 'NM1*DK*', 3)
        );
    }

    public function testAnOrderingProviderWithHalfAnAddressGetsNoN3N4(): void
    {
        $this->setTheOrderingProvider('7 ORDER ST', 'RANDOLPH', 'VT', '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertStringStartsWith('SE*', $segments[$this->position($segments, 'NM1*DK*') + 1]);
    }

    public function testAnInpatientStaySendsItsAdmissionAndDischargeDates(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_encounter SET pos_code = 21 WHERE pid = ? AND encounter = ?',
            [self::PID, self::ENC]
        );
        $this->fileHospitalizationDates('2026-08-28', '2026-09-02');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([['DTP', '435', 'D8', '20260828']], $this->elements($segments, 'DTP*435'));
        // DTP01 is a three-character qualifier: 096, not 96.
        $this->assertSame([['DTP', '096', 'D8', '20260902']], $this->elements($segments, 'DTP*096'));
        $this->assertSame([], array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'DTP*96*')));
    }

    public function testAnOfficeVisitSendsNoHospitalizationDates(): void
    {
        $this->fileHospitalizationDates('2026-08-28', '2026-09-02');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame([], array_filter(
            $segments,
            static fn(string $s): bool => str_starts_with($s, 'DTP*435*') || str_starts_with($s, 'DTP*096*')
        ));
    }

    public function testAChargeReferredByAnotherProviderNamesItsOwnInLoop2420F(): void
    {
        $this->setTheReferringProvider();
        $this->addAChargeWithItsOwnProvider('referring_provider_id', '', '', '', '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $own = 'NM1*DN*1*LINEPROVIDER*LEE*M***XX*1679576722';
        // The claim names the encounter's referring provider (loop 2310A); the second line names its own.
        $claimLevel = array_slice($segments, 0, $this->position($segments, 'LX*1'));
        $this->assertContains('NM1*DN*1*REFERRER*RITA****XX*1245319599', $claimLevel);
        $this->assertNotContains($own, $claimLevel);
        $this->assertNotContains($own, $this->serviceLine($segments, '99213'));
        $second = $this->serviceLine($segments, self::SECOND_CODE);
        $this->assertContains($own, $second);
        // 2420F is a name only: a referring provider's address is not sent.
        $this->assertSame([], array_values(array_filter($second, static fn(string $s): bool => str_starts_with($s, 'N3*') || str_starts_with($s, 'N4*'))));
        $this->assertStringNotContainsString('has no NPI', $this->log);
    }

    public function testAChargeThatNamesTheClaimsReferringProviderSendsNoLoop2420F(): void
    {
        $this->setTheReferringProvider();
        $this->addAChargeWithItsOwnProvider('referring_provider_id', '', '', '', '');
        QueryUtils::sqlStatementThrowException(
            'UPDATE billing SET referring_provider_id = ? WHERE pid = ? AND code = ?',
            [self::REFERRER, self::PID, self::SECOND_CODE]
        );

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertCount(1, array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'NM1*DN*')));
    }

    public function testAChargeWithItsOwnOrderingProviderNamesItInLoop2420EInPlaceOfTheEncounters(): void
    {
        $this->setTheOrderingProvider('', '', '', '');
        $this->addAChargeWithItsOwnProvider('ordering_provider_id', '9 LINE RD', 'BARRE', 'VT', '05641');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $encounters = 'NM1*DK*1*ORDERER*OLIVE****XX*1234567893';
        $first = $this->serviceLine($segments, '99213');
        $this->assertContains($encounters, $first);
        $second = $this->serviceLine($segments, self::SECOND_CODE);
        $this->assertNotContains($encounters, $second);
        $this->assertSame(
            ['NM1*DK*1*LINEPROVIDER*LEE*M***XX*1679576722', 'N3*9 LINE RD', 'N4*BARRE*VT*05641'],
            $this->loopAfter($second, 'NM1*DK*1*LINEPROVIDER*', 3)
        );
    }

    public function testAChargesOwnOrderingProviderIsNamedWhenTheEncounterHasNone(): void
    {
        $this->addAChargeWithItsOwnProvider('ordering_provider_id', '', '', '', '');

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertSame(
            ['NM1*DK*1*LINEPROVIDER*LEE*M***XX*1679576722'],
            array_values(array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'NM1*DK*')))
        );
        $second = $this->serviceLine($segments, self::SECOND_CODE);
        // No address on file: the name ends the line's loop.
        $this->assertSame(['NM1*DK*1*LINEPROVIDER*LEE*M***XX*1679576722'], array_slice($second, -1));
    }

    public function testALineProviderWithoutAnNpiIsNamedWithoutOneAndLogged(): void
    {
        $this->addAChargeWithItsOwnProvider('ordering_provider_id', '', '', '', '');
        QueryUtils::sqlStatementThrowException("UPDATE users SET npi = '' WHERE id = ?", [self::LINE_PROVIDER]);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertContains('NM1*DK*1*LINEPROVIDER*LEE*M', $this->serviceLine($segments, self::SECOND_CODE));
        $this->assertStringContainsString("*** Ordering provider of procedure '" . self::SECOND_CODE . "' has no NPI.", $this->log);
    }

    public function testALineOrderingProviderWithoutALastNameIsLogged(): void
    {
        $this->addAChargeWithItsOwnProvider('ordering_provider_id', '', '', '', '');
        // An address book entry kept under its organization only.
        QueryUtils::sqlStatementThrowException("UPDATE users SET lname = '', fname = '', mname = '' WHERE id = ?", [self::LINE_PROVIDER]);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertStringContainsString("*** Ordering provider of procedure '" . self::SECOND_CODE . "' has no last name.", $this->log);
        $this->assertStringNotContainsString('Referring provider of procedure', $this->log);
    }

    public function testALineReferringProviderWithoutALastNameIsLogged(): void
    {
        $this->setTheReferringProvider();
        $this->addAChargeWithItsOwnProvider('referring_provider_id', '', '', '', '');
        QueryUtils::sqlStatementThrowException("UPDATE users SET lname = '', fname = '', mname = '' WHERE id = ?", [self::LINE_PROVIDER]);

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertStringContainsString("*** Referring provider of procedure '" . self::SECOND_CODE . "' has no last name.", $this->log);
        $this->assertStringNotContainsString('Ordering provider of procedure', $this->log);
    }

    public function testADeletedOrderingProviderIsLoggedAndTheEncountersIsSent(): void
    {
        $this->setTheOrderingProvider('', '', '', '');
        $this->addAChargeWithItsOwnProvider('ordering_provider_id', '', '', '', '');
        $this->deleteTheLineProvider();

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertContains('NM1*DK*1*ORDERER*OLIVE****XX*1234567893', $this->serviceLine($segments, self::SECOND_CODE));
        $this->assertStringContainsString(
            "*** The ordering provider chosen for procedure '" . self::SECOND_CODE . "' no longer exists, so the claim does not name it.",
            $this->log
        );
        $this->assertStringNotContainsString('The referring provider chosen', $this->log);
    }

    public function testADeletedReferringProviderIsLoggedAndLoop2420FIsLeftOut(): void
    {
        $this->setTheReferringProvider();
        $this->addAChargeWithItsOwnProvider('referring_provider_id', '', '', '', '');
        $this->deleteTheLineProvider();

        [$segments, $edicount] = $this->generate();

        $this->assertTransactionIsWellFormed($segments, $edicount);
        $this->assertCount(1, array_filter($segments, static fn(string $s): bool => str_starts_with($s, 'NM1*DN*')));
        $this->assertStringContainsString(
            "*** The referring provider chosen for procedure '" . self::SECOND_CODE . "' no longer exists, so the claim does not name it.",
            $this->log
        );
        $this->assertStringNotContainsString('The ordering provider chosen', $this->log);
    }

    public function testAChargeWithNoProviderOfItsOwnIsNotLoggedAsMissingOne(): void
    {
        $this->setTheOrderingProvider('', '', '', '');
        $this->setTheReferringProvider();

        $this->generate();

        $this->assertStringNotContainsString('no longer exists', $this->log);
    }

    /**
     * What deleting an entry in the address book does: the users row goes, the charge keeps its id.
     */
    private function deleteTheLineProvider(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [self::LINE_PROVIDER]);
    }

    /**
     * An address book entry as the encounter's referring provider.
     */
    private function setTheReferringProvider(): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (id, username, password, authorized, fname, lname, npi, active, abook_type) " .
            "VALUES (?, '', '', 0, 'RITA', 'REFERRER', '1245319599', 1, 'external_provider')",
            [self::REFERRER]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_encounter SET referring_provider_id = ? WHERE pid = ? AND encounter = ?',
            [self::REFERRER, self::PID, self::ENC]
        );
    }

    /**
     * A second procedure on the claim that names an address book entry of its own in $column
     * (billing.referring_provider_id or billing.ordering_provider_id).
     */
    private function addAChargeWithItsOwnProvider(string $column, string $street, string $city, string $state, string $zip): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (id, username, password, authorized, fname, mname, lname, npi, street, city, state, zip, active, abook_type) " .
            "VALUES (?, '', '', 0, 'LEE', 'M', 'LINEPROVIDER', '1679576722', ?, ?, ?, ?, 1, 'external_provider')",
            [self::LINE_PROVIDER, $street, $city, $state, $zip]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id, " . ($column === 'referring_provider_id' ? 'referring_provider_id' : 'ordering_provider_id') . ") " .
            "VALUES (NOW(), 'CPT4', ?, ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 150.00, 'Office visit', 'ICD10|I10:', ?, ?)",
            [self::SECOND_CODE, self::PID, self::ENC, self::PRIMARY, self::LINE_PROVIDER]
        );
    }

    /**
     * @param list<string> $segments
     * @return list<string> the segments of the service line (loop 2400) that bills $code
     */
    private function serviceLine(array $segments, string $code): array
    {
        $line = [];
        $found = false;
        foreach ($segments as $segment) {
            if (str_starts_with($segment, 'LX*') || str_starts_with($segment, 'SE*')) {
                if ($found) {
                    return $line;
                }
                $line = [];
            }
            $line[] = $segment;
            $found = $found || str_starts_with($segment, 'SV1*HC:' . $code);
        }
        $this->fail("no service line bills $code");
    }

    /**
     * An address book entry as the encounter's ordering provider.
     */
    private function setTheOrderingProvider(string $street, string $city, string $state, string $zip): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (id, username, password, authorized, fname, lname, npi, street, city, state, zip, active, abook_type) " .
            "VALUES (?, '', '', 0, 'OLIVE', 'ORDERER', '1234567893', ?, ?, ?, ?, 1, 'external_provider')",
            [self::ORDERER, $street, $city, $state, $zip]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_encounter SET ordering_provider_id = ? WHERE pid = ? AND encounter = ?',
            [self::ORDERER, self::PID, self::ENC]
        );
    }

    /**
     * @return array{list<string>, int} the segments without their terminator, and the generator's segment count
     */
    private function generate(?int $payerId = null, ?ProfessionalClaimPresentationEvent $presentation = null): array
    {
        $log = '';
        $hlCount = 1;
        $edicount = 0;
        // SEFLAG true: write the SE trailer even when gen_x12_based_on_ins_co is on (which otherwise
        // leaves it to the batch). The payer ID is numeric, as BillingClaim::getSelectedPayerId() passes it.
        $out = X125010837P::genX12837P(
            self::PID,
            self::ENC,
            self::PARTNER,
            $log,
            false,
            true,
            $hlCount,
            $edicount,
            payerId: $payerId === null ? null : (string) $payerId,
            presentation: $presentation,
        );
        $this->assertIsString($log);
        $this->log = $log;
        $this->raw = $out;
        $segments = array_values(array_filter(
            array_map(trim(...), explode('~', $out)),
            static fn(string $s): bool => $s !== ''
        ));
        return [$segments, $edicount];
    }

    /**
     * ST through SE: the counts agree, the control numbers match, and no segment is written without
     * data elements.
     *
     * @param list<string> $segments
     */
    private function assertTransactionIsWellFormed(array $segments, int $edicount): void
    {
        $st = array_search(true, array_map(static fn(string $s): bool => str_starts_with($s, 'ST*'), $segments), true);
        $se = array_search(true, array_map(static fn(string $s): bool => str_starts_with($s, 'SE*'), $segments), true);
        $this->assertIsInt($st, 'the claim has an ST segment');
        $this->assertIsInt($se, 'the claim has an SE segment');
        $transaction = array_slice($segments, $st, $se - $st + 1);
        $seElements = explode('*', $segments[$se]);
        $stElements = explode('*', $segments[$st]);
        $this->assertSame((string) count($transaction), $seElements[1], 'SE01 is the number of segments from ST to SE');
        $this->assertSame($stElements[2], $seElements[2], 'SE02 repeats ST02');
        foreach ($transaction as $segment) {
            $this->assertStringContainsString('*', $segment, "segment '$segment' has data elements");
        }
        $this->assertGreaterThan(0, $edicount);
    }

    /**
     * @param list<string> $segments
     * @return list<list<string>> the elements of every segment with this id
     */
    private function elements(array $segments, string $id): array
    {
        $found = [];
        foreach ($segments as $segment) {
            if (str_starts_with($segment, $id . '*')) {
                $found[] = explode('*', $segment);
            }
        }
        $this->assertNotSame([], $found, "the claim has a $id segment");
        return $found;
    }

    /**
     * @param list<string> $segments
     * @return int the index of the first segment starting with $prefix
     */
    private function position(array $segments, string $prefix): int
    {
        foreach ($segments as $i => $segment) {
            if (str_starts_with($segment, $prefix)) {
                return $i;
            }
        }
        $this->fail("no segment starts with '$prefix'");
    }

    /**
     * @param list<string> $segments
     * @return list<string> the first segment starting with $prefix and the ones after it, $count in all
     */
    private function loopAfter(array $segments, string $prefix, int $count): array
    {
        foreach ($segments as $i => $segment) {
            if (str_starts_with($segment, $prefix)) {
                return array_slice($segments, $i, $count);
            }
        }
        $this->fail("no segment starts with '$prefix'");
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_activity WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_session WHERE session_id IN (?, ?)', [self::SESSION, self::OTHER_SESSION]);
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM codes WHERE code IN (?, ?, ?)', [self::MEASURE_CODE, self::LAB_CODE_CPT, self::LAB_CODE_HCPCS]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_misc_billing_options WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM addresses WHERE id IN (?, ?)', [self::ADDRESS_PRIMARY, self::ADDRESS_SECONDARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id IN (?, ?)', [self::PRIMARY, self::SECONDARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM facility WHERE id IN (?, ?)', [self::FACILITY, self::FACILITY_2]);
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::PARTNER]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM users WHERE id IN (?, ?, ?)',
            [self::ORDERER, self::REFERRER, self::LINE_PROVIDER]
        );
    }
}
