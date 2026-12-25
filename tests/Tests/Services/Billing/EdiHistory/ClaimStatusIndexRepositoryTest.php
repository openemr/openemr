<?php

/**
 * Database tests for ClaimStatusIndexRepository: indexing 277 claim statuses
 * and reading them back through ClaimStatusLookup.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve Wiig <https://github.com/Steve-Wiig>
 * @copyright Copyright (c) 2026 Steve Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\EdiHistory;

use OpenEMR\Billing\EdiHistory\ClaimStatusIndexer;
use OpenEMR\Billing\EdiHistory\ClaimStatusIndexRepository;
use OpenEMR\Billing\EdiHistory\ClaimStatusLookup;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class ClaimStatusIndexRepositoryTest extends TestCase
{
    private const FILE_NAME = 'test-claim-status.277';

    protected function setUp(): void
    {
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testIndexed277IsReadBackThroughLookup(): void
    {
        $text = self::twoClaims();
        $indexed = (new ClaimStatusIndexer(new ClaimStatusIndexRepository()))->indexText($text, self::FILE_NAME);
        self::assertTrue($indexed);

        $rows = ClaimStatusLookup::forCsvRows([
            ['FileName' => self::FILE_NAME, 'Trace' => '100-200'],
        ]);

        self::assertArrayHasKey(self::FILE_NAME . "\0" . '100-200', $rows);
        $row = $rows[self::FILE_NAME . "\0" . '100-200'];
        self::assertSame('EXAMPLE HEALTH PLAN (Payer)', $row['source']);
        self::assertSame('2026-01-28', $row['received']);
        self::assertStringContainsString('Accepted', $row['result']);
        self::assertStringContainsString('PAYERCLAIM99', $row['payer_numbers']);
    }

    public function testUnknownFileReturnsNothing(): void
    {
        $rows = ClaimStatusLookup::forCsvRows([
            ['FileName' => 'does-not-exist.277', 'Trace' => 'nope'],
        ]);
        self::assertSame([], $rows);
    }

    private static function twoClaims(): string
    {
        return self::interchange(self::transaction(
            '0001',
            'HL*4*3*PT~NM1*QC*1*DOE*JANE****MI*MEMBER1~'
            . 'TRN*2*100-200~STC*A1:19*20260128*WQ*257******** Payer has acknowledged receipt.~'
            . 'STC*A2:20:PR*20260128*WQ*257~REF*1K*PAYERCLAIM99~DTP*472*RD8*20260120-20260122~'
            . 'TRN*2*100-201~STC*A7:562:85*20260128*U*220~REF*1K*SECOND~'
        ));
    }

    private static function transaction(string $controlNumber, string $claims, string $sourceDate = "20260128"): string
    {
        return 'ST*277*' . $controlNumber . '*005010X214~'
            . 'BHT*0085*08*' . $controlNumber . '*20260127*0412*TH~'
            . 'HL*1**20*1~NM1*PR*2*EXAMPLE HEALTH PLAN*****PI*54321~TRN*1*888~DTP*050*D8*' . $sourceDate . '~'
            . 'HL*2*1*21*1~NM1*41*2*EXAMPLE CLINIC*****46*555~TRN*2*BATCH1~STC*A1:19*20260127*WQ*477~'
            . 'HL*3*2*19*1~NM1*85*2*EXAMPLE CLINIC*****XX*1999999999~TRN*1*PROVIDER1~STC*A1:19*20260127*WQ*477~'
            . $claims
            . 'SE*99*' . $controlNumber . '~';
    }

    private static function interchange(string ...$transactions): string
    {
        $isa = 'ISA*00*          *00*          *ZZ*CLEARINGHOUSE  *ZZ*SUBMITTER      '
            . '*260127*0412*^*00501*000000101*0*P*:~';
        $gs = 'GS*HN*CLEARINGHOUSE*SUBMITTER*20260127*0412*101*X*005010X214~';
        $ge = 'GE*' . count($transactions) . '*101~';
        $iea = 'IEA*1*000000101~';
        return $isa . $gs . implode('', $transactions) . $ge . $iea;
    }

    private function cleanUp(): void
    {
        $acks = QueryUtils::fetchRecords(
            "SELECT id FROM `x12_claim_ack_277` WHERE file_name = ?",
            [self::FILE_NAME]
        );
        foreach ($acks as $ack) {
            $id = $ack["id"] ?? null;
            if (!is_int($id) && !is_string($id)) {
                continue;
            }
            QueryUtils::sqlStatementThrowException("DELETE FROM `x12_claim_status_277` WHERE ack_id = ?", [$id]);
            QueryUtils::sqlStatementThrowException("DELETE FROM `x12_claim_ref_277` WHERE ack_id = ?", [$id]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM `x12_claim_ack_277` WHERE file_name = ?", [self::FILE_NAME]);
    }
    public function testEveryReceiptIsListedNewestFirst(): void
    {
        $indexer = new ClaimStatusIndexer(new ClaimStatusIndexRepository());
        self::assertTrue($indexer->indexText(self::twoClaims(), self::FILE_NAME));
        self::assertTrue($indexer->indexText(self::newerClaims(), self::FILE_NAME));

        $acks = QueryUtils::fetchRecords(
            "SELECT id FROM `x12_claim_ack_277` WHERE file_name = ? AND claim_reference = ?",
            [self::FILE_NAME, "100-200"]
        );
        self::assertCount(2, $acks, "both versions of the file are indexed");

        $rows = ClaimStatusLookup::forCsvRows([
            ["FileName" => self::FILE_NAME, "Trace" => "100-200"],
        ]);
        self::assertSame("2026-02-05; 2026-01-28", $rows[self::FILE_NAME . "\0" . "100-200"]["received"]);
        self::assertSame(
            "EXAMPLE HEALTH PLAN (Payer); EXAMPLE HEALTH PLAN (Payer)",
            $rows[self::FILE_NAME . "\0" . "100-200"]["source"]
        );
    }

    private static function newerClaims(): string
    {
        return self::interchange(self::transaction(
            "0002",
            "HL*4*3*PT~NM1*QC*1*DOE*JANE****MI*MEMBER1~"
            . "TRN*2*100-200~STC*A7:562:85*20260205*U*220~REF*1K*PAYERCLAIM99~"
            . "TRN*2*100-201~STC*A7:562:85*20260205*U*220~REF*1K*SECOND~",
            "20260205"
        ));
    }

    public function testPaddedCsvReferenceStillFindsTheClaim(): void
    {
        $indexer = new ClaimStatusIndexer(new ClaimStatusIndexRepository());
        self::assertTrue($indexer->indexText(self::twoClaims(), self::FILE_NAME));

        $rows = ClaimStatusLookup::forCsvRows([
            ["FileName" => self::FILE_NAME, "Trace" => "100-200  "],
        ]);

        self::assertSame(
            "EXAMPLE HEALTH PLAN (Payer)",
            $rows[self::FILE_NAME . "\0" . "100-200"]["source"]
        );
    }
}
