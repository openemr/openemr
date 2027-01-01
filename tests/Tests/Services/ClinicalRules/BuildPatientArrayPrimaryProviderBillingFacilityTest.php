<?php

/**
 * Service tests for buildPatientArrayPrimaryProviderBillingFacility().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Altispeed Technologies <https://www.altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalRules;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../library/clinical_rules.php';

class BuildPatientArrayPrimaryProviderBillingFacilityTest extends TestCase
{
    public function testQueryRunsWithBillingFacilityProviderFilterAndPagination(): void
    {
        $billingFacilityId = 9916998;
        $providerId = null;
        $patientDataId = null;
        $transactionId = null;
        $primaryPid = 99169981;
        $referralPid = 99169982;

        try {
            $providerId = QueryUtils::sqlInsert(
                "INSERT INTO users (username, fname, lname, active, authorized, billing_facility_id) VALUES (?, 'Test', 'Provider16998', 1, 1, ?)",
                ['test_prov_16998_' . bin2hex(random_bytes(4)), $billingFacilityId]
            );
            $patientDataId = QueryUtils::sqlInsert(
                "INSERT INTO patient_data (pid, pubpid, fname, lname, providerID) VALUES (?, ?, 'Primary', 'Patient16998', ?)",
                [$primaryPid, (string) $primaryPid, $providerId]
            );
            $transactionId = QueryUtils::sqlInsert(
                "INSERT INTO transactions (pid, title, user, groupname, authorized) VALUES (?, 'LBTref', 'admin', 'Default', 1)",
                [$referralPid]
            );
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO lbt_data (form_id, field_id, field_value) VALUES (?, 'refer_from', ?)",
                [$transactionId, (string) $providerId]
            );

            $rows = buildPatientArrayPrimaryProviderBillingFacility(1, 10, false, $billingFacilityId, $providerId);
            $this->assertIsArray($rows);
            $pids = [];
            foreach ($rows as $row) {
                $this->assertIsArray($row);
                $pid = $row['pid'] ?? null;
                $this->assertIsNumeric($pid);
                $pids[] = (int) $pid;
            }
            $this->assertSame([$primaryPid, $referralPid], $pids);

            $count = buildPatientArrayPrimaryProviderBillingFacility(0, 0, true, $billingFacilityId, $providerId);
            $this->assertSame(2, $count);

            $allForFacility = buildPatientArrayPrimaryProviderBillingFacility(1, 10, false, $billingFacilityId, null);
            $this->assertIsArray($allForFacility);
            $this->assertCount(2, $allForFacility);
        } finally {
            if ($transactionId !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM lbt_data WHERE form_id = ?", [$transactionId]);
                QueryUtils::sqlStatementThrowException("DELETE FROM transactions WHERE id = ?", [$transactionId]);
            }
            if ($patientDataId !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM patient_data WHERE id = ?", [$patientDataId]);
            }
            if ($providerId !== null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM users WHERE id = ?", [$providerId]);
            }
        }
    }
}
