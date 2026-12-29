<?php

/**
 * Isolated tests for ClaimStatusResponse: the statuses and errors read from
 * a claim status API response
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\RealTimeClaimStatus;

use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusLine;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusResponse;
use PHPUnit\Framework\TestCase;

final class ClaimStatusResponseTest extends TestCase
{
    public function testClaimStatusAndItsInformationalStatuses(): void
    {
        $response = new ClaimStatusResponse(200, [
            'claims' => [
                [
                    'claimStatus' => [
                        'statusCategoryCode' => 'F1',
                        'statusCategoryCodeValue' => 'Finalized/Payment',
                        'statusCode' => '65',
                        'statusCodeValue' => 'Claim/line has been paid.',
                        'effectiveDate' => '20261120',
                        'submittedAmount' => '150.00',
                        'amountPaid' => 98.5,
                        'paidDate' => '20261120',
                        'checkNumber' => 'EFT123',
                        'informationClaimStatuses' => [
                            ['statusCategoryCode' => 'F1', 'statusCode' => '107', 'statusCodeValue' => 'Processed according to contract'],
                            'not a status',
                        ],
                    ],
                ],
                ['claimStatus' => 'not an object'],
                'not a claim',
            ],
        ]);

        self::assertEquals([
            new ClaimStatusLine('F1', 'Finalized/Payment', '65', 'Claim/line has been paid.', '20261120', '150.00', '98.5', '20261120', 'EFT123'),
            new ClaimStatusLine('F1', '', '107', 'Processed according to contract', '20261120', '150.00', '98.5', '20261120', 'EFT123'),
        ], $response->statuses());
        self::assertSame([], $response->errors());
    }

    public function testClaimStatusWithOnlyInformationalStatuses(): void
    {
        $response = new ClaimStatusResponse(200, [
            'claims' => [[
                'claimStatus' => [
                    'amountPaid' => '0',
                    'informationClaimStatuses' => [['statusCategoryCode' => 'A2', 'effectiveDate' => '20261104']],
                ],
            ]],
        ]);

        self::assertEquals(
            [new ClaimStatusLine('A2', '', '', '', '20261104', '', '0', '', '')],
            $response->statuses(),
        );
    }

    public function testErrorsAreJoinedOnePerLine(): void
    {
        $response = new ClaimStatusResponse(400, [
            'errors' => [
                [
                    'field' => 'subscriber.memberId',
                    'code' => '72',
                    'description' => 'Invalid/Missing Subscriber/Insured ID',
                    'followupAction' => 'Please Correct and Resubmit',
                ],
                ['location' => 'body', 'value' => 'subscriber'],
                ['other' => 'nothing to show'],
                'not an error',
            ],
        ]);

        self::assertSame(
            [
                '72 - subscriber.memberId - Invalid/Missing Subscriber/Insured ID - Please Correct and Resubmit',
                'body - subscriber',
            ],
            $response->errors(),
        );
        self::assertSame([], $response->statuses());
    }

    public function testFailedRequestShowsNoStatusWhateverItsBody(): void
    {
        $claims = ['claims' => [['claimStatus' => ['statusCategoryCode' => 'F1', 'amountPaid' => '65']]]];

        self::assertCount(1, (new ClaimStatusResponse(200, $claims))->statuses());
        $failed = new ClaimStatusResponse(500, $claims);
        self::assertFalse($failed->isSuccessful());
        self::assertSame([], $failed->statuses());
    }

    public function testUnexpectedShapesGiveNothing(): void
    {
        $response = new ClaimStatusResponse(200, ['claims' => 'none', 'errors' => 'none']);

        self::assertSame([], $response->statuses());
        self::assertSame([], $response->errors());
    }
}
