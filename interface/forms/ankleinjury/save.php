<?php

/**
 * ankleinjury report.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Nikolai Vitsyn
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2004 Nikolai Vitsyn
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$formId = EncounterFormAccess::requestId(CurrentRequest::get()->query, 'id');
EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'ankleinjury');

if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit('form_ankleinjury', CurrentRequest::get()->request->all(), $formId, $userauthorized);
    (new FormService())->addForm($encounter, "Ankle Evaluation Form", $newid, "ankleinjury", $pid, $userauthorized);
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'ankleinjury');
    sqlStatement(
        "update form_ankleinjury set pid = ?,
            groupname = ?,
            user = ?,
            authorized = ?,
            activity = 1,
            date = NOW(),
            ankle_date_of_injuary = ?,
            ankle_work_related = ?,
            ankle_foot = ?,
            ankle_severity_of_pain = ?,
            ankle_significant_swelling = ?,
            ankle_onset_of_swelling = ?,
            ankle_how_did_injury_occur = ?,
            ankle_ottawa_bone_tenderness = ?,
            ankle_able_to_bear_weight_steps = ?,
            ankle_x_ray_interpretation = ?,
            ankle_additional_x_ray_notes = ?,
            ankle_diagnosis1 = ?,
            ankle_diagnosis2 = ?,
            ankle_diagnosis3 = ?,
            ankle_diagnosis4 = ?,
            ankle_plan = ?,
            ankle_additional_diagnisis = ? where id = ?",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "ankle_date_of_injuary"),
            InputString::of(CurrentRequest::get()->request, "ankle_work_related"),
            InputString::of(CurrentRequest::get()->request, "ankle_foot"),
            InputString::of(CurrentRequest::get()->request, "ankle_severity_of_pain"),
            InputString::of(CurrentRequest::get()->request, "ankle_significant_swelling"),
            InputString::of(CurrentRequest::get()->request, "ankle_onset_of_swelling"),
            InputString::of(CurrentRequest::get()->request, "ankle_how_did_injury_occur"),
            InputString::of(CurrentRequest::get()->request, "ankle_ottawa_bone_tenderness"),
            InputString::of(CurrentRequest::get()->request, "ankle_able_to_bear_weight_steps"),
            InputString::of(CurrentRequest::get()->request, "ankle_x_ray_interpretation"),
            InputString::of(CurrentRequest::get()->request, "ankle_additional_x_ray_notes"),
            InputString::of(CurrentRequest::get()->request, "ankle_diagnosis1"),
            InputString::of(CurrentRequest::get()->request, "ankle_diagnosis2"),
            InputString::of(CurrentRequest::get()->request, "ankle_diagnosis3"),
            InputString::of(CurrentRequest::get()->request, "ankle_diagnosis4"),
            InputString::of(CurrentRequest::get()->request, "ankle_plan"),
            InputString::of(CurrentRequest::get()->request, "ankle_additional_diagnisis"),
            $formId
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
