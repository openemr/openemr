<?php

/**
 * Database tests for the claim control numbers offered on Misc Billing Options.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\PayerClaimNumber;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class PayerClaimNumberTest extends TestCase
{
    private const PID = 99990091;
    private const ENC = 99990191;
    private const OTHER_ENC = 99990192;
    private const PRIMARY = 99990291;
    private const SECONDARY = 99990292;
    private const PRIMARY_SESSION = 99990691;
    private const SECONDARY_SESSION = 99990692;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO insurance_companies (id, name, cms_id) VALUES (?, ?, ?), (?, ?, ?)',
            [self::PRIMARY, 'TEST MEDICARE', 'TM001', self::SECONDARY, 'TEST MEDEX', 'TX002']
        );
        foreach (
            [
                [self::PRIMARY_SESSION, self::PRIMARY, '2026-09-15'],
                [self::SECONDARY_SESSION, self::SECONDARY, '2026-10-01'],
            ] as [$session, $payer, $checkDate]
        ) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO ar_session (session_id, payer_id, user_id, reference, check_date, deposit_date, pay_total, " .
                "payment_type, adjustment_code, post_to_date, patient_id, payment_method) " .
                "VALUES (?, ?, 1, 'TESTERA', ?, ?, 0, 'insurance', 'insurance_payment', ?, ?, 'electronic')",
                [$session, $payer, $checkDate, $checkDate, $checkDate, self::PID]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testEachNumberIsListedOnceWithItsPayerAndCheckDateNewestFirst(): void
    {
        // The primary's remit posts two lines under one number; the secondary's posts later.
        $this->post(1, self::PRIMARY_SESSION, 'ICNPRIMARY01', '2026-09-16 10:00:00');
        $this->post(2, self::PRIMARY_SESSION, 'ICNPRIMARY01', '2026-09-16 10:00:00');
        $this->post(3, self::SECONDARY_SESSION, 'ICNMEDEX0002', '2026-10-02 10:00:00');

        $numbers = PayerClaimNumber::forEncounter(self::PID, self::ENC);

        $this->assertEquals(
            [
                new PayerClaimNumber('ICNMEDEX0002', 'TEST MEDEX', '2026-10-01'),
                new PayerClaimNumber('ICNPRIMARY01', 'TEST MEDICARE', '2026-09-15'),
            ],
            $numbers
        );
    }

    public function testAReprocessedClaimListsItsNewNumberFirst(): void
    {
        $this->post(1, self::PRIMARY_SESSION, 'ICNOLD000001', '2026-09-16 10:00:00');
        $this->post(2, self::PRIMARY_SESSION, 'ICNNEW000002', '2026-09-30 10:00:00');

        $numbers = PayerClaimNumber::forEncounter(self::PID, self::ENC);

        $this->assertSame(['ICNNEW000002', 'ICNOLD000001'], array_map(
            static fn(PayerClaimNumber $n): string => $n->number,
            $numbers
        ));
    }

    public function testANumberPostedUnderTwoPayersIsListedOnceWithTheNewest(): void
    {
        // The same remit was posted under one insurance company, then again under another.
        $this->post(1, self::PRIMARY_SESSION, 'ICNSHARED001', '2026-09-16 10:00:00');
        $this->post(2, self::SECONDARY_SESSION, 'ICNSHARED001', '2026-10-02 10:00:00');
        $this->post(3, self::PRIMARY_SESSION, 'ICNPRIMARY01', '2026-09-16 10:00:00');

        $this->assertEquals(
            [
                new PayerClaimNumber('ICNSHARED001', 'TEST MEDEX', '2026-10-01'),
                new PayerClaimNumber('ICNPRIMARY01', 'TEST MEDICARE', '2026-09-15'),
            ],
            PayerClaimNumber::forEncounter(self::PID, self::ENC)
        );
    }

    public function testDeletedBlankAndOtherEncounterRowsAreLeftOut(): void
    {
        $this->post(1, self::PRIMARY_SESSION, 'ICNKEPT00001', '2026-09-16 10:00:00');
        $this->post(2, self::PRIMARY_SESSION, 'ICNDELETED01', '2026-09-17 10:00:00', deleted: true);
        $this->post(3, self::PRIMARY_SESSION, '', '2026-09-18 10:00:00');
        $this->post(4, self::PRIMARY_SESSION, 'ICNOTHERENC1', '2026-09-19 10:00:00', encounter: self::OTHER_ENC);

        $numbers = PayerClaimNumber::forEncounter(self::PID, self::ENC);

        $this->assertSame(['ICNKEPT00001'], array_map(
            static fn(PayerClaimNumber $n): string => $n->number,
            $numbers
        ));
    }

    public function testANumberPostedWithoutAPayerSessionUsesThePostDate(): void
    {
        $this->post(1, 0, 'ICNMANUAL001', '2026-09-20 10:00:00', postDate: '2026-09-20');

        $this->assertEquals(
            [new PayerClaimNumber('ICNMANUAL001', '', '2026-09-20')],
            PayerClaimNumber::forEncounter(self::PID, self::ENC)
        );
    }

    public function testAnEncounterWithNoRemitsHasNoNumbers(): void
    {
        $this->assertSame([], PayerClaimNumber::forEncounter(self::PID, self::ENC));
    }

    private function post(
        int $sequence,
        int $session,
        string $icn,
        string $postTime,
        bool $deleted = false,
        int $encounter = self::ENC,
        ?string $postDate = null,
    ): void {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO ar_activity (pid, encounter, sequence_no, code_type, code, modifier, payer_type, post_time, " .
            "post_user, session_id, pay_amount, adj_amount, memo, account_code, post_date, payer_claim_number, deleted) " .
            "VALUES (?, ?, ?, 'CPT4', '99213', '', 1, ?, 1, ?, 10.00, 0, '', 'IPP', ?, ?, ?)",
            [
                self::PID,
                $encounter,
                $sequence,
                $postTime,
                $session,
                $postDate,
                $icn,
                $deleted ? '2026-09-25 00:00:00' : null,
            ]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_activity WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ar_session WHERE session_id IN (?, ?)',
            [self::PRIMARY_SESSION, self::SECONDARY_SESSION]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM insurance_companies WHERE id IN (?, ?)',
            [self::PRIMARY, self::SECONDARY]
        );
    }
}
