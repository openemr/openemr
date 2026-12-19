<?php

/**
 * What a schedule shows about a patient beyond the name: date of birth, age on the schedule's
 * date, address, phones, social security number, and the primary insurance in effect on the
 * schedule's date. Left out of a schedule for a user who may not read demographics.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DateTimeImmutable;

/**
 * @phpstan-type PatientDetailsData array{
 *     dob: ?string,
 *     age: ?int,
 *     street: string,
 *     streetLine2: string,
 *     city: string,
 *     state: string,
 *     postalCode: string,
 *     phoneHome: string,
 *     phoneCell: string,
 *     phoneWork: string,
 *     ssn: string,
 *     insuranceName: string,
 *     insuranceId: string
 * }
 */
final readonly class SchedulePatientDetails
{
    public function __construct(
        public ?DateTimeImmutable $dob,
        public ?int $age,
        public string $street,
        public string $streetLine2,
        public string $city,
        public string $state,
        public string $postalCode,
        public string $phoneHome,
        public string $phoneCell,
        public string $phoneWork,
        public string $ssn,
        public string $insuranceName,
        public string $insuranceId,
    ) {
    }

    /**
     * @return PatientDetailsData
     */
    public function toArray(): array
    {
        return [
            'dob' => $this->dob?->format('Y-m-d'),
            'age' => $this->age,
            'street' => $this->street,
            'streetLine2' => $this->streetLine2,
            'city' => $this->city,
            'state' => $this->state,
            'postalCode' => $this->postalCode,
            'phoneHome' => $this->phoneHome,
            'phoneCell' => $this->phoneCell,
            'phoneWork' => $this->phoneWork,
            'ssn' => $this->ssn,
            'insuranceName' => $this->insuranceName,
            'insuranceId' => $this->insuranceId,
        ];
    }
}
