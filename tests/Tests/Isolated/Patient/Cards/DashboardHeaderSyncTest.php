<?php

/**
 * Isolated tests for what the patient dashboard does to the patient header when it loads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Patient\Cards\DashboardHeaderSync;
use OpenEMR\Patient\Cards\PatientFlagsViewCard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class DashboardHeaderSyncTest extends TestCase
{
    /**
     * @param array<string, string> $query
     */
    #[Test]
    #[DataProvider('dashboardLoads')]
    public function theDashboardDecidesWhatTheHeaderShows(array $query, int $sessionPid, DashboardHeaderSync $expected): void
    {
        $this->assertSame($expected, DashboardHeaderSync::forDashboard(new Request($query), $sessionPid));
    }

    /**
     * @return array<string, array{array<string, string>, int, DashboardHeaderSync}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dashboardLoads(): array
    {
        $patientChanged = [PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_PATIENT_CHANGED];
        return [
            'a plain load' => [[], 4, DashboardHeaderSync::Keep],
            'a link that opens a patient' => [['set_pid' => '4'], 4, DashboardHeaderSync::ShowOpenedPatient],
            'another flag error' => [[PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_SAVE_FAILED], 4, DashboardHeaderSync::Keep],
            'a refused change, another patient open' => [$patientChanged, 4, DashboardHeaderSync::ShowReplacingPatient],
            'a refused change, no patient open' => [$patientChanged, 0, DashboardHeaderSync::ClearPatient],
        ];
    }

    #[Test]
    public function onlyTheCasesThatShowAPatientGiveItToTheHeader(): void
    {
        $this->assertTrue(DashboardHeaderSync::ShowOpenedPatient->showsPatient());
        $this->assertTrue(DashboardHeaderSync::ShowReplacingPatient->showsPatient());
        $this->assertFalse(DashboardHeaderSync::Keep->showsPatient());
        $this->assertFalse(DashboardHeaderSync::ClearPatient->showsPatient());
    }
}
