<?php

/**
 * One patient a live patient search found: what its row shows, and what choosing it fills in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

final readonly class PatientMatch
{
    /**
     * @param string  $externalId the chart number (pubpid)
     * @param ?string $dob        Y-m-d, or null when not recorded
     * @param string  $phone      the number the search matched, or the first one on file
     */
    public function __construct(
        public int $pid,
        public string $externalId,
        public string $lname,
        public string $fname,
        public string $mname,
        public ?string $dob,
        public string $phone,
        public bool $inactive,
        public bool $deceased,
    ) {
    }

    /**
     * Last, first and middle name, as the appointment dialog and the finder show it.
     */
    public function name(): string
    {
        $given = trim($this->fname . ' ' . $this->mname);
        return $given === '' ? $this->lname : $this->lname . ', ' . $given;
    }

    /**
     * Whether the row is listed after the others: an inactive or deceased patient.
     */
    public function listedLast(): bool
    {
        return $this->inactive || $this->deceased;
    }

    /**
     * The row as the browser receives it. `dob` stays Y-m-d, as setpatient() expects it;
     * `dobText` is it in the site's date format.
     *
     * @param callable(string): string $formatDate
     * @return array{pid: int, externalId: string, lname: string, fname: string, name: string, dob: string, dobText: string, phone: string, inactive: bool, deceased: bool}
     */
    public function toArray(callable $formatDate): array
    {
        return [
            'pid' => $this->pid,
            'externalId' => $this->externalId,
            'lname' => $this->lname,
            'fname' => $this->fname,
            'name' => $this->name(),
            'dob' => $this->dob ?? '',
            'dobText' => $this->dob === null ? '' : $formatDate($this->dob),
            'phone' => $this->phone,
            'inactive' => $this->inactive,
            'deceased' => $this->deceased,
        ];
    }
}
