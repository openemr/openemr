<?php

/**
 * InsuranceLevel::fromPayerType(): the level a payment came from, as ar_activity.payer_type stores it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Insurance;

use OpenEMR\Services\Insurance\InsuranceLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InsuranceLevelTest extends TestCase
{
    /**
     * @return array<string, array{int, ?InsuranceLevel}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function payerTypes(): array
    {
        return [
            'the patient' => [0, null],
            'primary' => [1, InsuranceLevel::Primary],
            'secondary' => [2, InsuranceLevel::Secondary],
            'tertiary' => [3, InsuranceLevel::Tertiary],
            'past the last level' => [4, null],
            'negative' => [-1, null],
        ];
    }

    #[Test]
    #[DataProvider('payerTypes')]
    public function aPayerTypeNamesItsLevel(int $payerType, ?InsuranceLevel $expected): void
    {
        self::assertSame($expected, InsuranceLevel::fromPayerType($payerType));
    }
}
