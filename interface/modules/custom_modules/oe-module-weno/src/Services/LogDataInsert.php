<?php

/**
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author  Kofi Appiah <kkappiah@medsov.com>
 * @copyright Copyright (c) 2020 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2023 Omega Systems Group International <info@omegasystemsgroup.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule\Services;

use OpenEMR\Rx\Weno\WenoPrescriptionLog;

class LogDataInsert
{
    private readonly WenoPrescriptionLog $prescriptionLog;

    public function __construct(?WenoPrescriptionLog $prescriptionLog = null)
    {
        $this->prescriptionLog = $prescriptionLog ?? new WenoPrescriptionLog();
    }

    /**
     * @param array<string, mixed> $insertdata
     * @return bool true when the row was written, false when the database rejected it
     */
    public function insertPrescriptions(array $insertdata): bool
    {
        return $this->prescriptionLog->insert($insertdata);
    }

    /**
     * @param array<string, mixed> $updatedata
     * @return bool true when the statement ran, false when the database rejected it
     */
    public function updatePrescriptions(array $updatedata): bool
    {
        return $this->prescriptionLog->update($updatedata);
    }
}
