<?php

/**
 * The facility ZIP denial is one rule for the 837 log and the hold.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\Claim;
use OpenEMR\Billing\FacilityZipDenial;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FacilityZipDenialTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string, string, int, int, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function claimProvider(): array
    {
        return [
            'short United States billing ZIP' => ['US', '12345', 'US', '123456789', '11', 1, 2, true, false],
            'blank country is a US ZIP' => ['', '12345', 'US', '123456789', '11', 1, 2, true, false],
            'nine digit billing ZIP' => ['United States', '123456789', 'US', '123456789', '11', 1, 2, false, false],
            'ten digits is still short of the rule' => ['US', '1234567890', 'US', '123456789', '11', 1, 2, true, false],
            'Puerto Rico short ZIP' => ['Puerto Rico', '00901', 'US', '123456789', '11', 1, 2, true, false],
            'Guam nine digit ZIP' => ['GU', '969101234', 'US', '123456789', '11', 1, 2, false, false],
            'Canada short ZIP' => ['Canada', '12345', 'US', '123456789', '11', 1, 2, false, false],
            'British Virgin Islands short ZIP' => ['British Virgin Islands', 'VG1110', 'US', '123456789', '11', 1, 2, false, false],
            'short service ZIP on a different facility' => ['US', '123456789', 'US', '20202', '11', 1, 2, false, true],
            'home visit omits the service ZIP' => ['US', '123456789', 'US', '20202', '12', 1, 2, false, false],
            'the service facility is the billing facility' => ['US', '123456789', 'US', '20202', '11', 7, 7, false, false],
            'both facilities are short' => ['USA', '10101', 'United States of America', '20202', '11', 1, 2, true, true],
        ];
    }

    #[DataProvider('claimProvider')]
    public function testForClaim(
        string $billingCountry,
        string $billingZip,
        string $serviceCountry,
        string $serviceZip,
        string $pos,
        int $billingId,
        int $serviceId,
        bool $billingDenies,
        bool $serviceDenies,
    ): void {
        $denial = FacilityZipDenial::forClaim($this->claim(
            $billingCountry,
            $billingZip,
            $serviceCountry,
            $serviceZip,
            $pos,
            $billingId,
            $serviceId,
        ));

        self::assertSame($billingDenies, $denial->billing);
        self::assertSame($serviceDenies, $denial->service);
        self::assertSame($billingDenies || $serviceDenies, $denial->willDeny());
    }

    public function testALaterDirectClaimDropsTheBillingDenial(): void
    {
        $denial = FacilityZipDenial::forClaim($this->claim('US', '10101', 'US', '123456789', '11', 1, 2));

        self::assertTrue($denial->billing);
        $later = $denial->withoutBillingLoop();
        self::assertFalse($later->billing);
        self::assertFalse($later->service);
        self::assertFalse($later->willDeny());
    }

    public function testLogTextIsTheGeneratorSentence(): void
    {
        $denial = FacilityZipDenial::forClaim($this->claim('US', '10101', 'US', '20202', '11', 1, 2));

        self::assertSame(
            FacilityZipDenial::BILLING_ZIP_LOG . "\n" . FacilityZipDenial::SERVICE_ZIP_LOG,
            $denial->logText(),
        );
    }

    public function testAForeignPostalThatLosesLettersIsNotTheZipDenial(): void
    {
        $denial = FacilityZipDenial::forClaim($this->claim('Canada', '123456789', 'Canada', '123456789', '11', 1, 2));

        self::assertFalse($denial->willDeny());
        self::assertTrue(FacilityZipDenial::foreignPostalLosesLetters('Canada', 'K1A 0B1'));
        self::assertFalse(FacilityZipDenial::foreignPostalLosesLetters('Canada', '12345'));
        self::assertFalse(FacilityZipDenial::foreignPostalLosesLetters('US', 'K1A 0B1'));
        self::assertFalse(FacilityZipDenial::foreignPostalLosesLetters('', 'K1A 0B1'));
    }

    public function testBothMissingFacilitiesDoNotSendTheServiceLoop(): void
    {
        $claim = new class extends Claim {
            public function __construct()
            {
                $this->billing_facility = null;
                $this->facility = null;
            }

            public function billingFacilityCountry(): string
            {
                return 'US';
            }

            public function billingFacilityZip(): string
            {
                return '123456789';
            }

            public function facilityCountry(): string
            {
                return 'US';
            }

            public function facilityZip(): string
            {
                return '20202';
            }

            public function facilityPOS(): string
            {
                return '11';
            }
        };
        $denial = FacilityZipDenial::forClaim($claim);

        self::assertFalse($denial->service);
        self::assertFalse($denial->willDeny());
    }

    private function claim(
        string $billingCountry,
        string $billingZip,
        string $serviceCountry,
        string $serviceZip,
        string $pos,
        int $billingId,
        int $serviceId,
    ): Claim {
        return new class ($billingCountry, $billingZip, $serviceCountry, $serviceZip, $pos, $billingId, $serviceId) extends Claim {
            public function __construct(
                private readonly string $billingCountry,
                private readonly string $billingZip,
                private readonly string $serviceCountry,
                private readonly string $serviceZip,
                private readonly string $pos,
                int $billingId,
                int $serviceId,
            ) {
                $this->billing_facility = ['id' => $billingId];
                $this->facility = ['id' => $serviceId];
            }

            public function billingFacilityCountry(): string
            {
                return $this->billingCountry;
            }

            public function billingFacilityZip(): string
            {
                return $this->billingZip;
            }

            public function facilityCountry(): string
            {
                return $this->serviceCountry;
            }

            public function facilityZip(): string
            {
                return $this->serviceZip;
            }

            public function facilityPOS(): string
            {
                return $this->pos;
            }
        };
    }
}
