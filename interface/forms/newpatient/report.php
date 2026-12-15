<?php

/**
 * Encounter form report function.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Robert Down <robertdown@live.com
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2023 Robert Down <robertdown@live.com
 * @copyright Copyright (c) 2023 Providence Healthtech
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\AppointmentService;
use OpenEMR\Services\FHIR\MedicationDispense\FhirMedicationDispenseLocalDispensaryService;
use OpenEMR\Services\Globals\GlobalFeaturesEnum;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;
use OpenEMR\Services\UserTaxonomyService;

function newpatient_report($pid, $encounter, $cols, $id): void
{
    // A visit whose facility was deleted still has its summary shown.
    $res = sqlStatement(
        "select e.*, f.name as facility_name, bf.name as billing_facility_name from form_encounter as e "
        . "left join facility as f on f.id = e.facility_id "
        . "left join facility as bf on bf.id = e.billing_facility where e.pid=? and e.id=?",
        [$pid, $id]
    );
    $twig = new TwigContainer(__DIR__, OEGlobalsBag::getInstance()->getKernel());
    $t = $twig->getTwig();
    $encounters = [];
    $userService = new UserService();
    $taxonomyNames = (new UserTaxonomyService())->getNames();
    while ($result = sqlFetchArray($res)) {
        $hasAccess = (empty($result['sensitivity']) || AclMain::aclCheckCore('sensitivities', $result['sensitivity']));
        $calendar_category = (new AppointmentService())->getOneCalendarCategory($result['pc_catid']);

        if ($hasAccess) {
            $reason = $result['reason'];
            $rawProvider = $userService->getUser($result["provider_id"]);
            $provider = ($rawProvider !== false)
                ? $rawProvider['fname'] .
                    (($rawProvider['mname'] ?? '') ? " " . $rawProvider['mname'] . " " : " ") .
                    $rawProvider['lname'] .
                    ($rawProvider['suffix'] ? ", " . $rawProvider['suffix'] : '') .
                    ($rawProvider['valedictory'] ? ", " . $rawProvider['valedictory'] : '')
                : false;
            $rawRefProvider = $userService->getUser($result["referring_provider_id"]);
            $referringProvider = ($rawRefProvider !== false)
                ? $rawRefProvider['fname'] . " " . $rawRefProvider['lname']
                : false;
            $posCode = sprintf('%02d', trim($result['pos_code'] ?? ''));
            $posCode = ($posCode !== '00') ? $posCode : false;
            $facility_name = $result['facility_name'];
            $billingFacilityName = is_string($result['billing_facility_name'] ?? null) && $result['billing_facility_name'] !== ''
                ? $result['billing_facility_name']
                : false;
            $taxonomy = is_string($result['provider_taxonomy'] ?? null) && $result['provider_taxonomy'] !== ''
                ? $result['provider_taxonomy'] . (isset($taxonomyNames[$result['provider_taxonomy']]) ? ' (' . $taxonomyNames[$result['provider_taxonomy']] . ')' : '')
                : false;
        } else {
            $reason = false;
            $provider = false;
            $referringProvider = false;
            $posCode = false;
            $facility_name = false;
            $billingFacilityName = false;
            $taxonomy = false;
        }

        $encounterRecord = [
            'category' => xl_appt_category($calendar_category[0]['pc_catname']),
            'reason' => $reason,
            'provider' => $provider,
            'referringProvider' => $referringProvider,
            'taxonomy' => $taxonomy,
            'posCode' => $posCode,
            'facility' => $facility_name,
            'billingFacility' => $billingFacilityName,
        ];
        // interface/globals.php stores inhouse_pharmacy as a boolean (true for db
        // values 1/2/3, false for 0/unset), so getInt() throws on the boolean.
        if (OEGlobalsBag::getInstance()->getBoolean(GlobalFeaturesEnum::INHOUSE_PHARMACY->value)) {
            $encounterUuid = UuidRegistry::uuidToString($result['uuid']);
            $patientService = new PatientService();
            $patientUuid = UuidRegistry::uuidToString($patientService->getUuid($pid));
            $localDispensary = new FhirMedicationDispenseLocalDispensaryService();
            $medications = $localDispensary->getDispensedMedicationSummaryForEncounter($patientUuid, $encounterUuid);
            $encounterRecord['dispensedMedications'] = $medications;
        }
        $encounters[] = $encounterRecord;
    }
    // TODO: @adunsulag in future EMR version switch this to templates/newpatient/report.html.twig
    echo $t->render("templates/report.html.twig", ['encounters' => $encounters]);
}
