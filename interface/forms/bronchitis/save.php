<?php

/**
 * bronchitis report.php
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
EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'bronchitis');

if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit('form_bronchitis', CurrentRequest::get()->request->all(), $formId, $userauthorized);
    (new FormService())->addForm($encounter, "Bronchitis Form", $newid, "bronchitis", $pid, $userauthorized);
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'bronchitis');
    sqlStatement(
        "update form_bronchitis set pid = ?,
            groupname = ?,
            user = ?,
            authorized = ?,
            activity = 1,
            date = NOW(),
            bronchitis_date_of_illness=?,
            bronchitis_hpi=?,
            bronchitis_ops_fever=?,
            bronchitis_ops_cough=?,
            bronchitis_ops_dizziness=?,
            bronchitis_ops_chest_pain=?,
            bronchitis_ops_dyspnea=?,
            bronchitis_ops_sweating=?,
            bronchitis_ops_wheezing=?,
            bronchitis_ops_malaise=?,
            bronchitis_ops_sputum=?,
            bronchitis_ops_appearance=?,
            bronchitis_ops_all_reviewed=?,
            bronchitis_review_of_pmh=?,
            bronchitis_review_of_medications=?,
            bronchitis_review_of_allergies=?,
            bronchitis_review_of_sh=?,
            bronchitis_review_of_fh=?,
            bronchitis_tms_normal_right=?,
            bronchitis_tms_normal_left=?,
            bronchitis_nares_normal_right=?,
            bronchitis_nares_normal_left=?,
            bronchitis_tms_thickened_right=?,
            bronchitis_tms_thickened_left=?,
            bronchitis_tms_af_level_right=?,
            bronchitis_tms_af_level_left=?,
            bronchitis_nares_swelling_right=?,
            bronchitis_nares_swelling_left=?,
            bronchitis_tms_retracted_right=?,
            bronchitis_tms_retracted_left=?,
            bronchitis_nares_discharge_right=?,
            bronchitis_nares_discharge_left=?,
            bronchitis_tms_bulging_right=?,
            bronchitis_tms_bulging_left=?,
            bronchitis_tms_perforated_right=?,
            bronchitis_tms_perforated_left=?,
            bronchitis_tms_nares_not_examined=?,
            bronchitis_no_sinus_tenderness=?,
            bronchitis_oropharynx_normal=?,
            bronchitis_sinus_tenderness_frontal_right=?,
            bronchitis_sinus_tenderness_frontal_left=?,
            bronchitis_oropharynx_erythema=?,
            bronchitis_oropharynx_exudate=?,
            bronchitis_oropharynx_abcess=?,
            bronchitis_oropharynx_ulcers=?,
            bronchitis_sinus_tenderness_maxillary_right=?,
            bronchitis_sinus_tenderness_maxillary_left=?,
            bronchitis_oropharynx_appearance=?,
            bronchitis_sinus_tenderness_not_examined=?,
            bronchitis_oropharynx_not_examined=?,
            bronchitis_heart_pmi=?,
            bronchitis_heart_s3=?,
            bronchitis_heart_s4=?,
            bronchitis_heart_click=?,
            bronchitis_heart_rub=?,
            bronchitis_heart_murmur=?,
            bronchitis_heart_grade=?,
            bronchitis_heart_location=?,
            bronchitis_heart_normal=?,
            bronchitis_heart_not_examined=?,
            bronchitis_lungs_bs_normal=?,
            bronchitis_lungs_bs_reduced=?,
            bronchitis_lungs_bs_increased=?,
            bronchitis_lungs_crackles_lll=?,
            bronchitis_lungs_crackles_rll=?,
            bronchitis_lungs_crackles_bll=?,
            bronchitis_lungs_rubs_lll=?,
            bronchitis_lungs_rubs_rll=?,
            bronchitis_lungs_rubs_bll=?,
            bronchitis_lungs_wheezes_lll=?,
            bronchitis_lungs_wheezes_rll=?,
            bronchitis_lungs_wheezes_bll=?,
            bronchitis_lungs_wheezes_dll=?,
            bronchitis_lungs_normal_exam=?,
            bronchitis_lungs_not_examined=?,
            bronchitis_diagnostic_tests=?,
            diagnosis1_bronchitis_form=?,
            diagnosis2_bronchitis_form=?,
            diagnosis3_bronchitis_form=?,
            diagnosis4_bronchitis_form=?,
            bronchitis_additional_diagnosis=?,
            bronchitis_treatment=? where id=?",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "bronchitis_date_of_illness"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_hpi"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_fever"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_cough"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_dizziness"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_chest_pain"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_dyspnea"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_sweating"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_wheezing"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_malaise"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_sputum"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_appearance"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_ops_all_reviewed"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_review_of_pmh"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_review_of_medications"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_review_of_allergies"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_review_of_sh"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_review_of_fh"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_normal_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_normal_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_normal_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_normal_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_thickened_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_thickened_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_af_level_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_af_level_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_swelling_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_swelling_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_retracted_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_retracted_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_discharge_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_nares_discharge_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_bulging_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_bulging_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_perforated_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_perforated_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_tms_nares_not_examined"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_no_sinus_tenderness"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_normal"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_sinus_tenderness_frontal_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_sinus_tenderness_frontal_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_erythema"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_exudate"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_abcess"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_ulcers"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_sinus_tenderness_maxillary_right"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_sinus_tenderness_maxillary_left"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_appearance"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_sinus_tenderness_not_examined"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_oropharynx_not_examined"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_pmi"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_s3"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_s4"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_click"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_rub"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_murmur"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_grade"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_location"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_normal"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_heart_not_examined"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_bs_normal"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_bs_reduced"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_bs_increased"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_crackles_lll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_crackles_rll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_crackles_bll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_rubs_lll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_rubs_rll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_rubs_bll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_wheezes_lll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_wheezes_rll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_wheezes_bll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_wheezes_dll"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_normal_exam"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_lungs_not_examined"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_diagnostic_tests"),
            InputString::of(CurrentRequest::get()->request, "diagnosis1_bronchitis_form"),
            InputString::of(CurrentRequest::get()->request, "diagnosis2_bronchitis_form"),
            InputString::of(CurrentRequest::get()->request, "diagnosis3_bronchitis_form"),
            InputString::of(CurrentRequest::get()->request, "diagnosis4_bronchitis_form"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_additional_diagnosis"),
            InputString::of(CurrentRequest::get()->request, "bronchitis_treatment"),
            $formId
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
