<?php

/**
 * Isolated tests for the claim payments the ERA posting report lists apart:
 * not found, with a claim id OpenEMR did not send.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EraPosting;

use OpenEMR\Billing\EraPosting\ClaimIssue;
use OpenEMR\Billing\EraPosting\ClaimPayment;
use OpenEMR\Billing\EraPosting\ClaimPostingResult;
use OpenEMR\Billing\EraPosting\ClaimsBilledElsewhere;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ClaimsBilledElsewhereTest extends TestCase
{
    #[DataProvider('claimIdProvider')]
    public function testTellsAClaimIdOfOursByItsForm(string $claimId, bool $ours): void
    {
        $this->assertSame($ours, self::claim($claimId)->hasOurClaimIdForm());
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function claimIdProvider(): array
    {
        return [
            'pid-encounter' => ['42-7', true],
            'a space for the hyphen' => ['42 7', true],
            'something after the encounter' => ['42-7-2', true],
            'an account number of another system' => ['SMI00123RR', false],
            'digits only' => ['427', false],
            'letters before the hyphen' => ['AB-7', false],
            'letters after the hyphen' => ['42-7A', false],
            'four parts' => ['42-7-2-1', false],
            'nothing' => ['', false],
        ];
    }

    public function testKeepsAClaimNotFoundWithAnotherSystemsClaimId(): void
    {
        $kept = new ClaimsBilledElsewhere();

        $this->assertTrue($kept->keep(self::claim('SMI00123RR', 80.10), self::postingResult([ClaimIssue::ClaimNotFound])));
        $this->assertTrue($kept->keep(self::claim('JON00456RR', 19.95), self::postingResult([ClaimIssue::ClaimNotFound, ClaimIssue::Denied])));

        $this->assertSame(2, $kept->count());
        $this->assertSame(100.05, $kept->totalPaid());
        $this->assertSame(['SMI00123RR', 'JON00456RR'], array_map(static fn(ClaimPayment $claim): string => $claim->ourClaimId, $kept->claims()));
    }

    public function testLeavesAClaimIdThatFitsMoreThanOnePatientInTheReport(): void
    {
        $kept = new ClaimsBilledElsewhere();

        $this->assertFalse($kept->keep(
            self::claim('99990213'),
            self::postingResult([ClaimIssue::ClaimNotFound, ClaimIssue::ClaimIdAmbiguous])
        ));
        $this->assertSame(0, $kept->count());
    }

    public function testLeavesAClaimIdOfOursThatWasNotFoundInTheReport(): void
    {
        $kept = new ClaimsBilledElsewhere();

        $this->assertFalse($kept->keep(self::claim('99990049-1'), self::postingResult([ClaimIssue::ClaimNotFound])));
        $this->assertSame(0, $kept->count());
        $this->assertSame(0.0, $kept->totalPaid());
    }

    public function testLeavesAClaimThatWasFoundInTheReport(): void
    {
        $kept = new ClaimsBilledElsewhere();

        // Found by the patient's name after the payer dropped the hyphen: posted, or denied, as any claim.
        $this->assertFalse($kept->keep(self::claim('427'), self::postingResult([])));
        $this->assertFalse($kept->keep(self::claim('427'), self::postingResult([ClaimIssue::Denied])));
        $this->assertSame([], $kept->claims());
    }

    public function testOneListForARequest(): void
    {
        $request = new Request();
        ClaimsBilledElsewhere::forRequest($request)->keep(self::claim('SMI00123RR'), self::postingResult([ClaimIssue::ClaimNotFound]));

        $this->assertSame(1, ClaimsBilledElsewhere::forRequest($request)->count());
        $this->assertSame(0, ClaimsBilledElsewhere::forRequest(new Request())->count());
    }

    public function testTheServiceDayIsRead(): void
    {
        $this->assertSame('2026-10-01', self::claim('42-7')->serviceDay());
        $this->assertSame('', self::claim('42-7', serviceDate: '')->serviceDay());
    }

    private static function claim(string $claimId, float $paid = 0.0, string $serviceDate = '20261001'): ClaimPayment
    {
        return new ClaimPayment(
            checkNumber: 'CHK 100',
            checkDate: '20261020',
            productionDate: '20261019',
            ourClaimId: $claimId,
            claimStatusCode: '1',
            payerClaimId: 'ICN123',
            serviceDate: $serviceDate,
            patientFirstName: 'ANNE',
            patientLastName: 'SAMPLE',
            warnings: '',
            crossover: 0,
            serviceLines: [],
            paymentAmount: $paid,
        );
    }

    /**
     * @param list<ClaimIssue> $issues
     */
    private static function postingResult(array $issues): ClaimPostingResult
    {
        return new ClaimPostingResult(
            pid: 0,
            encounter: 0,
            invoiceNumber: '',
            level: 1,
            claimStatusCode: '1',
            sessionId: 0,
            issues: $issues,
            paymentsPosted: 0.0,
            adjustmentsPosted: 0.0,
            chargesAdded: 0.0,
            levelClosed: false,
            secondaryQueued: false,
            lines: [],
        );
    }
}
