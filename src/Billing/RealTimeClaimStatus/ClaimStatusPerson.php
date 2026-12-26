<?php

/**
 * The subscriber or dependent a claim status request is about
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\RealTimeClaimStatus;

final readonly class ClaimStatusPerson
{
    /**
     * @param ?string $gender M or F, or null when unknown
     */
    public function __construct(
        public string $firstName,
        public string $lastName,
        public \DateTimeImmutable $dateOfBirth,
        public ?string $gender,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $person = [
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'dateOfBirth' => $this->dateOfBirth->format('Ymd'),
        ];
        if ($this->gender !== null) {
            $person['gender'] = $this->gender;
        }
        return $person;
    }
}
