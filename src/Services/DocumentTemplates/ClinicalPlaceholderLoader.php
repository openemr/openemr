<?php

/**
 * Loads a patient's age, latest vitals, and treating provider for the clinical template placeholders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\DocumentTemplates;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\VitalsService;

final readonly class ClinicalPlaceholderLoader
{
    private PatientService $patientService;
    private bool $metric;

    /**
     * @param ?bool $vitalsAllowed whether the viewer may see vitals; null decides from the active session
     */
    public function __construct(
        ?PatientService $patientService = null,
        ?int $unitsOfMeasurement = null,
        private ?bool $vitalsAllowed = null,
    ) {
        $this->patientService = $patientService ?? new PatientService();
        $units = $unitsOfMeasurement ?? OEGlobalsBag::getInstance()->getInt('units_of_measurement');
        $this->metric = $units === VitalsService::MEASUREMENT_PERSIST_IN_METRIC
            || $units === VitalsService::MEASUREMENT_METRIC_ONLY;
    }

    /**
     * The provider is the encounter's when $encounter names one, otherwise the patient's primary provider.
     * The age is as of the encounter's date when $encounter names one, otherwise as of today.
     * Each vital is the most recent nonzero value on a vitals form that has not been deleted,
     * taken on or before the encounter's date when $encounter names one.
     * The vitals are empty unless the viewer may see them.
     */
    public function load(int $pid, int $encounter): ClinicalPlaceholders
    {
        $patient = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                pd.DOB,
                DATE_FORMAT(fe.date, '%Y%m%d') AS encounter_ymd,
                DATE_FORMAT(fe.date, '%Y-%m-%d 23:59:59') AS encounter_day_end,
                u.title,
                u.fname,
                u.mname,
                u.lname,
                u.specialty
            FROM patient_data AS pd
            LEFT JOIN form_encounter AS fe ON fe.pid = pd.pid AND fe.encounter = ?
            LEFT JOIN
                users AS u
                ON u.id = COALESCE(NULLIF(fe.provider_id, 0), pd.providerID)
            WHERE pd.pid = ?
            SQL,
            [$encounter, $pid],
        )[0] ?? [];
        $dayEnd = $patient['encounter_day_end'] ?? null;
        $cutoff = is_string($dayEnd) ? $dayEnd : null;

        $vitals = ($this->vitalsAllowed ?? self::sessionMayViewVitals()) ? $this->latestVitals($pid, $cutoff) : [];

        $dob = $patient['DOB'] ?? null;
        $asOf = $patient['encounter_ymd'] ?? null;
        $age = is_string($dob) && $dob !== '' && $dob !== '0000-00-00'
            ? $this->patientService->getPatientAgeDisplay($dob, is_string($asOf) ? $asOf : null)
            : '';

        return ClinicalPlaceholders::fromRecords(
            $age,
            $vitals,
            $patient,
            $this->metric,
        );
    }

    /**
     * Each vital is the most recent nonzero value on a vitals form that has not been deleted,
     * taken at or before $cutoff when one is given.
     *
     * @return array<mixed> row with weight, height and BMI columns
     */
    private function latestVitals(int $pid, ?string $cutoff): array
    {
        return QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                (
                    SELECT fv.weight FROM form_vitals AS fv
                    INNER JOIN
                        forms AS f
                        ON f.form_id = fv.id AND f.formdir = 'vitals' AND f.deleted = 0
                    WHERE fv.pid = ? AND fv.weight > 0 AND fv.date <= COALESCE(?, fv.date)
                    ORDER BY fv.date DESC, fv.id DESC LIMIT 1
                ) AS weight,
                (
                    SELECT fv.height FROM form_vitals AS fv
                    INNER JOIN
                        forms AS f
                        ON f.form_id = fv.id AND f.formdir = 'vitals' AND f.deleted = 0
                    WHERE fv.pid = ? AND fv.height > 0 AND fv.date <= COALESCE(?, fv.date)
                    ORDER BY fv.date DESC, fv.id DESC LIMIT 1
                ) AS height,
                (
                    SELECT fv.BMI FROM form_vitals AS fv
                    INNER JOIN
                        forms AS f
                        ON f.form_id = fv.id AND f.formdir = 'vitals' AND f.deleted = 0
                    WHERE fv.pid = ? AND fv.BMI > 0 AND fv.date <= COALESCE(?, fv.date)
                    ORDER BY fv.date DESC, fv.id DESC LIMIT 1
                ) AS BMI
            SQL,
            [$pid, $cutoff, $pid, $cutoff, $pid, $cutoff],
        )[0] ?? [];
    }

    /**
     * A portal patient may see their own vitals; the portal guards already bind the session to that patient.
     * Staff need the medical record ACL that guards vitals elsewhere in the chart.
     */
    private static function sessionMayViewVitals(): bool
    {
        return SessionWrapperFactory::getInstance()->getActiveSession()->has('patient_portal_onsite_two')
            || AclMain::aclCheckCore('patients', 'med');
    }
}
