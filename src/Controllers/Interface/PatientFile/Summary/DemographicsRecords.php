<?php

/**
 * The patient records the Demographics page's cards show, read by the entry point.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

final readonly class DemographicsRecords
{
    /**
     * @param array<mixed> $patient the patient_data row, with DOB_YMD
     * @param array<mixed>|false $employer the most recent employer_data row
     * @param array<mixed>|false $primaryInsurance the primary insurance_data row (copay, provider, effdate,
     *        effdate_end), false when the patient has none
     * @param string $insuranceCompany the primary insurance company's name, '' when none
     */
    public function __construct(
        public array $patient,
        public array|false $employer,
        public array|false $primaryInsurance,
        public string $insuranceCompany,
    ) {
    }
}
