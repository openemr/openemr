<?php

/**
 * Isolated tests for LineCode and the LinePosting payloads built on it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PaymentProcessing;

use OpenEMR\PaymentProcessing\LineCode;
use OpenEMR\PaymentProcessing\LinePosting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineCodeIsolatedTest extends TestCase
{
    #[DataProvider('lineKeyProvider')]
    public function testFromLineKeySplitsAtTheFirstColon(int|string $key, int|string $code, string $modifier): void
    {
        $line = LineCode::fromLineKey($key);

        $this->assertSame($code, $line->code);
        $this->assertSame($modifier, $line->modifier);
    }

    /**
     * @return array<string, array{int|string, int|string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lineKeyProvider(): array
    {
        return [
            'no modifier' => ['Z0001', 'Z0001', ''],
            'one modifier' => ['Z0001:ZZ', 'Z0001', 'ZZ'],
            'several modifiers stay together' => ['Z0001:ZZ:YY', 'Z0001', 'ZZ:YY'],
            'leading colon is not split' => [':ZZ', ':ZZ', ''],
            'trailing colon gives an empty modifier' => ['Z0001:', 'Z0001', ''],
            'empty key' => ['', '', ''],
            'numeric key stays an int' => [99999, 99999, ''],
        ];
    }

    public function testPaymentPayload(): void
    {
        $this->assertSame([
            'patientId' => 1,
            'encounterId' => 2,
            'codeType' => 'HCPCS',
            'code' => 'Z0001',
            'modifier' => 'ZZ',
            'payerType' => 1,
            'postDate' => '2026-08-04',
            'postUser' => '7',
            'sessionId' => 3,
            'memo' => 'check 100',
            'payAmount' => '25.00',
            'adjustmentAmount' => '0.0',
            'payerClaimNumber' => null,
        ], LinePosting::payment(1, 2, 3, '25.00', 'Z0001:ZZ', 1, 'check 100', 'HCPCS', '7', '2026-08-04'));
    }

    public function testAdjustmentPayload(): void
    {
        $this->assertSame([
            'patientId' => 1,
            'encounterId' => 2,
            'codeType' => 'HCPCS',
            'code' => 99999,
            'modifier' => '',
            'payerType' => '2',
            'postUser' => '7',
            'sessionId' => 3,
            'payAmount' => '0.0',
            'adjustmentAmount' => '12.55',
            'memo' => 'Adjust code 45',
            'payerClaimNumber' => 'CLM0000123456',
        ], LinePosting::adjustment(1, 2, 3, '12.55', 99999, '2', 'Adjust code 45', 'HCPCS', '7', 'CLM0000123456'));
    }

    public function testProductLineKeepsANullCodeTypeAndAFloatAmount(): void
    {
        $payload = LinePosting::adjustment(1, 2, 3, 12.5, 'PROD:42', '1', 'Adj from collt report', null, 7);

        $this->assertNull($payload['codeType']);
        $this->assertSame('PROD', $payload['code']);
        $this->assertSame('42', $payload['modifier']);
        $this->assertSame(12.5, $payload['adjustmentAmount']);
    }
}
