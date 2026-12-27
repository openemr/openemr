<?php

/**
 * The 837P facility ZIP a payer will deny, shared by the claim log and the hold.
 *
 * A short ZIP is a denial for a blank country, the United States, or a US
 * territory. A named country outside that list is not. Loop 2310C is omitted
 * for a home visit and when the service facility is the billing facility, so
 * that ZIP is not a denial. A pay-to address is not part of this rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use Composer\Pcre\Preg;

final readonly class FacilityZipDenial
{
    public const BILLING_ZIP_LOG = '*** Billing facility zip is not 9 digits. '
        . '837P loop 2010AA requires a 9-digit ZIP for US addresses; payers may reject the claim.';

    public const SERVICE_ZIP_LOG = '*** Service facility zip is not 9 digits. '
        . '837P loop 2310C requires a 9-digit ZIP for US addresses; payers may reject the claim.';

    /**
     * Country names and codes whose postal code is a USPS ZIP, with punctuation removed.
     * The British Virgin Islands are not in this list.
     *
     * @var list<non-empty-string>
     */
    private const UNITED_STATES_POSTAL = [
        'US',
        'USA',
        'UNITEDSTATES',
        'UNITEDSTATESOFAMERICA',
        'PR',
        'PRI',
        'PUERTORICO',
        'COMMONWEALTHOFPUERTORICO',
        'GU',
        'GUM',
        'GUAM',
        'VI',
        'VIR',
        'VIRGINISLANDSUS',
        'USVI',
        'USVIRGINISLANDS',
        'UNITEDSTATESVIRGINISLANDS',
        'AS',
        'ASM',
        'AMERICANSAMOA',
        'MP',
        'MNP',
        'NORTHERNMARIANAISLANDS',
        'CNMI',
    ];

    private function __construct(
        public bool $billing,
        public bool $service,
    ) {
    }

    /**
     * The ZIP the 837 log writes, read from the claim the generator builds.
     *
     * Billing and service ZIPs are the digit-only values Claim::x12Zip() sends.
     */
    public static function forClaim(Claim $claim): self
    {
        $billing = self::nineDigitZipApplies(
            $claim->billingFacilityCountry(),
            $claim->billingFacilityZip(),
        );
        $service = self::serviceLocationIsSent($claim)
            && self::nineDigitZipApplies(
                $claim->facilityCountry(),
                $claim->facilityZip(),
            );

        return new self($billing, $service);
    }

    public function willDeny(): bool
    {
        return $this->billing || $this->service;
    }

    /**
     * Direct sends the billing provider once, on the first claim of a partner.
     * A later claim in that batch does not repeat loop 2010AA.
     */
    public function withoutBillingLoop(): self
    {
        return new self(false, $this->service);
    }

    /**
     * The same sentences the 837 log writes, one per denying ZIP.
     */
    public function logText(): string
    {
        $lines = [];
        if ($this->billing) {
            $lines[] = self::BILLING_ZIP_LOG;
        }
        if ($this->service) {
            $lines[] = self::SERVICE_ZIP_LOG;
        }

        return implode("\n", $lines);
    }

    /**
     * A named country outside the United States and its territories whose stored
     * postal code contains a letter. Digit reduction drops that letter. The
     * 837P generator does not send N404, so the stored code is not what goes out.
     */
    public static function foreignPostalLosesLetters(string $country, string $postal): bool
    {
        if (Preg::match('/\p{L}/u', $postal) !== 1) {
            return false;
        }
        $letters = self::countryLetters($country);
        if ($letters === '') {
            return false;
        }

        return !self::isUnitedStates($letters);
    }

    /**
     * Loop 2310C is omitted for a home visit and when the service facility
     * is the billing facility. The generator uses the same two checks.
     */
    private static function serviceLocationIsSent(Claim $claim): bool
    {
        if ((int) $claim->facilityPOS() === 12) {
            return false;
        }

        $billing = $claim->billing_facility;
        $service = $claim->facility;
        if (!is_array($billing) || !is_array($service)) {
            // A missing row is the generator's null offset. Both missing
            // does not enter loop 2310C. One missing still compares.
            return is_array($billing) || is_array($service);
        }

        return ($billing['id'] ?? null) != ($service['id'] ?? null);
    }

    /**
     * A short ZIP is a denial for a blank country, the United States, or a US territory.
     *
     * Puerto Rico, Guam, American Samoa, the Northern Mariana Islands, and the
     * US Virgin Islands use a USPS ZIP. A named country outside that list does not.
     */
    private static function nineDigitZipApplies(string $country, string $zip): bool
    {
        if (strlen($zip) === 9) {
            return false;
        }
        $letters = self::countryLetters($country);
        if ($letters === '') {
            return true;
        }

        return self::isUnitedStates($letters);
    }

    private static function countryLetters(string $country): string
    {
        $letters = Preg::replace('/[^\p{L}]/u', '', $country);

        return mb_strtoupper($letters, 'UTF-8');
    }

    /**
     * @param non-empty-string $letters country with punctuation and spaces removed
     */
    private static function isUnitedStates(string $letters): bool
    {
        return in_array($letters, self::UNITED_STATES_POSTAL, true);
    }
}
