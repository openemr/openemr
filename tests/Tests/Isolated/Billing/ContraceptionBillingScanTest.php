<?php

/**
 * Isolated tests for the contraceptive method scan of a visit's services.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\ContraceptionBillingScan;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ContraceptionBillingScanTest extends TestCase
{
    /** Initial-consult MA codes and the related_code each one carries. */
    private const array RELATED_CODES = [
        'MA-IUD' => 'IPPFCM:4360;CPT4:58300',
        'MA-PILL' => 'IPPFCM:4110',
        'MA-BOTH' => ';IPPFCM:4110;IPPF2:1;IPPFCM:4360',
    ];

    /** IPPFCM method codes and their CYP factors. */
    private const array CYP = [
        '4110' => 0.0667,
        '4360' => 4.6,
    ];

    public function testNoContraceptionServiceFallsBackToTheDefaultProvider(): void
    {
        $result = self::scanner()->scan([self::line('CPT4', '99213', '7')], 12);

        $this->assertFalse($result->found());
        $this->assertSame('', $result->methodCode);
        $this->assertSame(-1.0, $result->cyp);
        $this->assertSame(12, $result->providerId);
    }

    public function testKeepsTheSelectedServicesProvider(): void
    {
        $result = self::scanner()->scan([self::line('MA', 'MA-PILL', '7')], 12);

        $this->assertTrue($result->found());
        $this->assertSame('4110', $result->methodCode);
        $this->assertSame(0.0667, $result->cyp);
        $this->assertSame(7, $result->providerId);
    }

    public function testSelectedServiceWithoutProviderFallsBackToTheDefault(): void
    {
        $result = self::scanner()->scan([self::line('MA', 'MA-PILL', '0')], 12);

        $this->assertSame('4110', $result->methodCode);
        $this->assertSame(12, $result->providerId);
    }

    public function testHighestCypWinsAcrossServicesAndKeepsItsProvider(): void
    {
        $result = self::scanner()->scan([
            self::line('MA', 'MA-PILL', '7'),
            self::line('MA', 'MA-IUD', '8'),
            self::line('MA', 'MA-PILL', '9'),
        ], 12);

        $this->assertSame('4360', $result->methodCode);
        $this->assertSame(4.6, $result->cyp);
        $this->assertSame(8, $result->providerId);
    }

    public function testReadsEveryIppfcmEntryOfOneService(): void
    {
        $result = self::scanner()->scan([self::line('MA', 'MA-BOTH', '7')]);

        $this->assertSame('4360', $result->methodCode);
        $this->assertSame(7, $result->providerId);
    }

    public function testTrimsTheBillingCodeAndSkipsOtherCodeTypes(): void
    {
        $asked = [];
        $scanner = new ContraceptionBillingScan(
            static function (string $code) use (&$asked): string {
                $asked[] = $code;
                return self::RELATED_CODES[$code] ?? '';
            },
            static fn(string $method): float => self::CYP[$method] ?? 0.0,
        );

        $scanner->scan([self::line('ICD10', 'Z30.0', '7'), self::line('MA', ' MA-PILL ', '7')]);

        $this->assertSame(['MA-PILL'], $asked);
    }

    public function testMethodMissingFromCodesStillCountsWithZeroCyp(): void
    {
        $scanner = new ContraceptionBillingScan(
            static fn(string $code): string => 'IPPFCM:9999',
            static fn(string $method): float => 0.0,
        );

        $result = $scanner->scan([self::line('MA', 'MA-X', '5')]);

        $this->assertSame('9999', $result->methodCode);
        $this->assertSame(0.0, $result->cyp);
        $this->assertSame(5, $result->providerId);
    }

    private static function scanner(): ContraceptionBillingScan
    {
        return new ContraceptionBillingScan(
            static fn(string $code): string => self::RELATED_CODES[$code] ?? '',
            static fn(string $method): float => self::CYP[$method] ?? 0.0,
        );
    }

    /**
     * @return array{code_type: string, code: string, provider_id: string}
     */
    private static function line(string $codeType, string $code, string $providerId): array
    {
        return ['code_type' => $codeType, 'code' => $code, 'provider_id' => $providerId];
    }
}
