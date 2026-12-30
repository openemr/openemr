<?php

/**
 * A provider one service line of a claim names in place of the encounter's: the charge's
 * own referring or ordering provider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class ClaimLineProvider
{
    /**
     * Values as the claim writes them: Claim::lineOrderingProvider() and
     * lineReferringProvider() clean them for X12.
     *
     * @param string $npi digits, or '' when the provider has none the claim can send
     * @param string $zip digits
     */
    public function __construct(
        public string $lastName,
        public string $firstName,
        public string $middleName,
        public string $npi,
        public string $street = '',
        public string $city = '',
        public string $state = '',
        public string $zip = '',
    ) {
    }

    /**
     * Whether the address is complete enough for N3 and N4: a street, a city, a state and a
     * 5 or 9 digit ZIP. A segment without data elements is invalid X12.
     */
    public function hasAddress(): bool
    {
        return $this->street !== ''
            && $this->city !== ''
            && $this->state !== ''
            && in_array(strlen($this->zip), [5, 9], true);
    }
}
