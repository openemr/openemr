<?php

/**
 * The patient of an appointment on a schedule. Details are null when the user may not read
 * demographics: the schedule then shows the name only, as the calendar does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use DomainException;

/**
 * @phpstan-import-type PatientDetailsData from SchedulePatientDetails
 * @phpstan-type PatientData array{
 *     pid: int,
 *     pubpid: string,
 *     name: string,
 *     lastName: string,
 *     firstName: string,
 *     middleName: string,
 *     details: ?PatientDetailsData
 * }
 */
final readonly class SchedulePatient
{
    public function __construct(
        public int $pid,
        public string $pubpid,
        public string $lastName,
        public string $firstName,
        public string $middleName,
        public ?SchedulePatientDetails $details,
    ) {
        if ($pid <= 0) {
            throw new DomainException('Schedule patient ID must be positive');
        }
    }

    /**
     * "Last, First Middle", or whichever parts are there.
     */
    public function name(): string
    {
        $given = trim($this->firstName . ' ' . $this->middleName);
        if ($this->lastName === '') {
            return $given;
        }
        return $given === '' ? $this->lastName : $this->lastName . ', ' . $given;
    }

    /**
     * @return PatientData
     */
    public function toArray(): array
    {
        return [
            'pid' => $this->pid,
            'pubpid' => $this->pubpid,
            'name' => $this->name(),
            'lastName' => $this->lastName,
            'firstName' => $this->firstName,
            'middleName' => $this->middleName,
            'details' => $this->details?->toArray(),
        ];
    }
}
