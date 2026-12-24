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
use OpenEMR\Forms\NewPatient\VisitSummary;
use OpenEMR\Services\AppointmentService;
use OpenEMR\Services\FHIR\MedicationDispense\FhirMedicationDispenseLocalDispensaryService;
use OpenEMR\Services\Globals\GlobalFeaturesEnum;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;
use OpenEMR\Services\UserTaxonomyService;

function newpatient_report($pid, $encounter, $cols, $id): void
{
    $rows = (is_numeric($pid) && is_numeric($id)) ? VisitSummary::rows((int) $pid, (int) $id) : [];
    $twig = new TwigContainer(__DIR__, OEGlobalsBag::getInstance()->getKernel());
    $t = $twig->getTwig();
    $encounters = [];
    $userService = new UserService();
    $taxonomyNames = (new UserTaxonomyService())->getNames();
    foreach ($rows as $result) {
        $hasAccess = (empty($result['sensitivity']) || AclMain::aclCheckCore('sensitivities', $result['sensitivity']));
        $facilityNames = VisitSummary::facilityNames($result, $hasAccess);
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
            $taxonomy = is_string($result['provider_taxonomy'] ?? null) && $result['provider_taxonomy'] !== ''
                ? $result['provider_taxonomy'] . (isset($taxonomyNames[$result['provider_taxonomy']]) ? ' (' . $taxonomyNames[$result['provider_taxonomy']] . ')' : '')
                : false;
        } else {
            $reason = false;
            $provider = false;
            $referringProvider = false;
            $posCode = false;
            $taxonomy = false;
        }

        $encounterRecord = [
            'category' => xl_appt_category($calendar_category[0]['pc_catname']),
            'reason' => $reason,
            'provider' => $provider,
            'referringProvider' => $referringProvider,
            'taxonomy' => $taxonomy,
            'posCode' => $posCode,
            'facility' => $facilityNames['facility'],
            'billingFacility' => $facilityNames['billingFacility'],
        ];
        // interface/globals.php stores inhouse_pharmacy as a boolean (true for db
        // values 1/2/3, false for 0/unset), so getInt() throws on the boolean.
        $inhousePharmacy = OEGlobalsBag::getInstance()->getBoolean(GlobalFeaturesEnum::INHOUSE_PHARMACY->value);
        if (VisitSummary::showsDispensedMedications($hasAccess, $inhousePharmacy)) {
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
