<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\CheckoutPaymentSplit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutPaymentSplitTest extends TestCase
{
    #[DataProvider('copayOwedCases')]
    public function testCopayOwed(mixed $policyCopay, float $paid, float $expected): void
    {
        $this->assertSame($expected, CheckoutPaymentSplit::copayOwed($policyCopay, $paid));
    }

    /**
     * @return array<string, array{mixed, float, float}>
     */
    public static function copayOwedCases(): array
    {
        return [
            'nothing paid yet' => ['20', 0.0, 20.0],
            'partly paid' => ['20.00', 5.5, 14.5],
            'paid in full' => ['20', 20.0, 0.0],
            'paid more than the copay' => ['20', 25.0, 0.0],
            'no copay stored' => ['', 0.0, 0.0],
            'no policy' => [null, 0.0, 0.0],
            'text instead of an amount' => ['see card', 0.0, 0.0],
        ];
    }

    #[DataProvider('splitCases')]
    public function testSplit(float $amount, float $owed, float $copay, float $rest): void
    {
        $this->assertSame(['copay' => $copay, 'rest' => $rest], CheckoutPaymentSplit::split($amount, $owed));
    }

    /**
     * @return array<string, array{float, float, float, float}>
     */
    public static function splitCases(): array
    {
        return [
            'exactly the copay' => [20.0, 20.0, 20.0, 0.0],
            'less than the copay' => [5.0, 20.0, 5.0, 0.0],
            'copay and balance' => [50.3, 20.1, 20.1, 30.2],
            'no copay owed' => [40.0, 0.0, 0.0, 40.0],
            'nothing paid' => [0.0, 20.0, 0.0, 0.0],
        ];
    }
}
