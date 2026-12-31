<?php

/**
 * Forms generated from formsWiz
 * script to save Review of Systems Checks Form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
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

$formIdInput = InputInt::of(CurrentRequest::get()->query, 'id');
$formId = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;

EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'reviewofs');

if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit("form_reviewofs", $_POST, $formId, $userauthorized);
    (new FormService())->addForm($encounter, "Review of Systems Checks", $newid, "reviewofs", $pid, $userauthorized);
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'reviewofs');
    sqlStatement(
        "UPDATE form_reviewofs set pid = ?,
            groupname=?,
            user=?,
            authorized=?,
            activity=1,
            date = NOW(),
            fever=?,
            chills=?,
            night_sweats=?,
            weight_loss=?,
            poor_appetite=?,
            insomnia=?,
            fatigued=?,
            depressed=?,
            hyperactive=?,
            exposure_to_foreign_countries=?,
            cataracts=?,
            cataract_surgery=?,
            glaucoma=?,
            double_vision=?,
            blurred_vision=?,
            poor_hearing=?,
            headaches=?,
            ringing_in_ears=?,
            bloody_nose=?,
            sinusitis=?,
            sinus_surgery=?,
            dry_mouth=?,
            strep_throat=?,
            tonsillectomy=?,
            swollen_lymph_nodes=?,
            throat_cancer=?,
            throat_cancer_surgery=?,
            heart_attack=?,
            irregular_heart_beat=?,
            chest_pains=?,
            shortness_of_breath=?,
            high_blood_pressure=?,
            heart_failure=?,
            poor_circulation=?,
            vascular_surgery=?,
            cardiac_catheterization=?,
            coronary_artery_bypass=?,
            heart_transplant=?,
            stress_test=?,
            emphysema=?,
            chronic_bronchitis=?,
            interstitial_lung_disease=?,
            shortness_of_breath_2=?,
            lung_cancer=?,
            lung_cancer_surgery=?,
            pheumothorax=?,
            stomach_pains=?,
            peptic_ulcer_disease=?,
            gastritis=?,
            endoscopy=?,
            polyps=?,
            colonoscopy=?,
            colon_cancer=?,
            colon_cancer_surgery=?,
            ulcerative_colitis=?,
            crohns_disease=?,
            appendectomy=?,
            divirticulitis=?,
            divirticulitis_surgery=?,
            gall_stones=?,
            cholecystectomy=?,
            hepatitis=?,
            cirrhosis_of_the_liver=?,
            splenectomy=?,
            kidney_failure=?,
            kidney_stones=?,
            kidney_cancer=?,
            kidney_infections=?,
            bladder_infections=?,
            bladder_cancer=?,
            prostate_problems=?,
            prostate_cancer=?,
            kidney_transplant=?,
            sexually_transmitted_disease=?,
            burning_with_urination=?,
            discharge_from_urethra=?,
            rashes=?,
            infections=?,
            ulcerations=?,
            pemphigus=?,
            herpes=?,
            osetoarthritis=?,
            rheumotoid_arthritis=?,
            lupus=?,
            ankylosing_sondlilitis=?,
            swollen_joints=?,
            stiff_joints=?,
            broken_bones=?,
            neck_problems=?,
            back_problems=?,
            back_surgery=?,
            scoliosis=?,
            herniated_disc=?,
            shoulder_problems=?,
            elbow_problems=?,
            wrist_problems=?,
            hand_problems=?,
            hip_problems=?,
            knee_problems=?,
            ankle_problems=?,
            foot_problems=?,
            insulin_dependent_diabetes=?,
            noninsulin_dependent_diabetes=?,
            hypothyroidism=?,
            hyperthyroidism=?,
            cushing_syndrom=?,
            addison_syndrom=?,
            additional_notes=? WHERE id=?",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            (InputString::of(CurrentRequest::get()->request, "fever")),
            (InputString::of(CurrentRequest::get()->request, "chills")),
            (InputString::of(CurrentRequest::get()->request, "night_sweats")),
            (InputString::of(CurrentRequest::get()->request, "weight_loss")),
            (InputString::of(CurrentRequest::get()->request, "poor_appetite")),
            (InputString::of(CurrentRequest::get()->request, "insomnia")),
            (InputString::of(CurrentRequest::get()->request, "fatigued")),
            (InputString::of(CurrentRequest::get()->request, "depressed")),
            (InputString::of(CurrentRequest::get()->request, "hyperactive")),
            (InputString::of(CurrentRequest::get()->request, "exposure_to_foreign_countries")),
            (InputString::of(CurrentRequest::get()->request, "cataracts")),
            (InputString::of(CurrentRequest::get()->request, "cataract_surgery")),
            (InputString::of(CurrentRequest::get()->request, "glaucoma")),
            (InputString::of(CurrentRequest::get()->request, "double_vision")),
            (InputString::of(CurrentRequest::get()->request, "blurred_vision")),
            (InputString::of(CurrentRequest::get()->request, "poor_hearing")),
            (InputString::of(CurrentRequest::get()->request, "headaches")),
            (InputString::of(CurrentRequest::get()->request, "ringing_in_ears")),
            (InputString::of(CurrentRequest::get()->request, "bloody_nose")),
            (InputString::of(CurrentRequest::get()->request, "sinusitis")),
            (InputString::of(CurrentRequest::get()->request, "sinus_surgery")),
            (InputString::of(CurrentRequest::get()->request, "dry_mouth")),
            (InputString::of(CurrentRequest::get()->request, "strep_throat")),
            (InputString::of(CurrentRequest::get()->request, "tonsillectomy")),
            (InputString::of(CurrentRequest::get()->request, "swollen_lymph_nodes")),
            (InputString::of(CurrentRequest::get()->request, "throat_cancer")),
            (InputString::of(CurrentRequest::get()->request, "throat_cancer_surgery")),
            (InputString::of(CurrentRequest::get()->request, "heart_attack")),
            (InputString::of(CurrentRequest::get()->request, "irregular_heart_beat")),
            (InputString::of(CurrentRequest::get()->request, "chest_pains")),
            (InputString::of(CurrentRequest::get()->request, "shortness_of_breath")),
            (InputString::of(CurrentRequest::get()->request, "high_blood_pressure")),
            (InputString::of(CurrentRequest::get()->request, "heart_failure")),
            (InputString::of(CurrentRequest::get()->request, "poor_circulation")),
            (InputString::of(CurrentRequest::get()->request, "vascular_surgery")),
            (InputString::of(CurrentRequest::get()->request, "cardiac_catheterization")),
            (InputString::of(CurrentRequest::get()->request, "coronary_artery_bypass")),
            (InputString::of(CurrentRequest::get()->request, "heart_transplant")),
            (InputString::of(CurrentRequest::get()->request, "stress_test")),
            (InputString::of(CurrentRequest::get()->request, "emphysema")),
            (InputString::of(CurrentRequest::get()->request, "chronic_bronchitis")),
            (InputString::of(CurrentRequest::get()->request, "interstitial_lung_disease")),
            (InputString::of(CurrentRequest::get()->request, "shortness_of_breath_2")),
            (InputString::of(CurrentRequest::get()->request, "lung_cancer")),
            (InputString::of(CurrentRequest::get()->request, "lung_cancer_surgery")),
            (InputString::of(CurrentRequest::get()->request, "pheumothorax")),
            (InputString::of(CurrentRequest::get()->request, "stomach_pains")),
            (InputString::of(CurrentRequest::get()->request, "peptic_ulcer_disease")),
            (InputString::of(CurrentRequest::get()->request, "gastritis")),
            (InputString::of(CurrentRequest::get()->request, "endoscopy")),
            (InputString::of(CurrentRequest::get()->request, "polyps")),
            (InputString::of(CurrentRequest::get()->request, "colonoscopy")),
            (InputString::of(CurrentRequest::get()->request, "colon_cancer")),
            (InputString::of(CurrentRequest::get()->request, "colon_cancer_surgery")),
            (InputString::of(CurrentRequest::get()->request, "ulcerative_colitis")),
            (InputString::of(CurrentRequest::get()->request, "crohns_disease")),
            (InputString::of(CurrentRequest::get()->request, "appendectomy")),
            (InputString::of(CurrentRequest::get()->request, "divirticulitis")),
            (InputString::of(CurrentRequest::get()->request, "divirticulitis_surgery")),
            (InputString::of(CurrentRequest::get()->request, "gall_stones")),
            (InputString::of(CurrentRequest::get()->request, "cholecystectomy")),
            (InputString::of(CurrentRequest::get()->request, "hepatitis")),
            (InputString::of(CurrentRequest::get()->request, "cirrhosis_of_the_liver")),
            (InputString::of(CurrentRequest::get()->request, "splenectomy")),
            (InputString::of(CurrentRequest::get()->request, "kidney_failure")),
            (InputString::of(CurrentRequest::get()->request, "kidney_stones")),
            (InputString::of(CurrentRequest::get()->request, "kidney_cancer")),
            (InputString::of(CurrentRequest::get()->request, "kidney_infections")),
            (InputString::of(CurrentRequest::get()->request, "bladder_infections")),
            (InputString::of(CurrentRequest::get()->request, "bladder_cancer")),
            (InputString::of(CurrentRequest::get()->request, "prostate_problems")),
            (InputString::of(CurrentRequest::get()->request, "prostate_cancer")),
            (InputString::of(CurrentRequest::get()->request, "kidney_transplant")),
            (InputString::of(CurrentRequest::get()->request, "sexually_transmitted_disease")),
            (InputString::of(CurrentRequest::get()->request, "burning_with_urination")),
            (InputString::of(CurrentRequest::get()->request, "discharge_from_urethra")),
            (InputString::of(CurrentRequest::get()->request, "rashes")),
            (InputString::of(CurrentRequest::get()->request, "infections")),
            (InputString::of(CurrentRequest::get()->request, "ulcerations")),
            (InputString::of(CurrentRequest::get()->request, "pemphigus")),
            (InputString::of(CurrentRequest::get()->request, "herpes")),
            (InputString::of(CurrentRequest::get()->request, "osetoarthritis")),
            (InputString::of(CurrentRequest::get()->request, "rheumotoid_arthritis")),
            (InputString::of(CurrentRequest::get()->request, "lupus")),
            (InputString::of(CurrentRequest::get()->request, "ankylosing_sondlilitis")),
            (InputString::of(CurrentRequest::get()->request, "swollen_joints")),
            (InputString::of(CurrentRequest::get()->request, "stiff_joints")),
            (InputString::of(CurrentRequest::get()->request, "broken_bones")),
            (InputString::of(CurrentRequest::get()->request, "neck_problems")),
            (InputString::of(CurrentRequest::get()->request, "back_problems")),
            (InputString::of(CurrentRequest::get()->request, "back_surgery")),
            (InputString::of(CurrentRequest::get()->request, "scoliosis")),
            (InputString::of(CurrentRequest::get()->request, "herniated_disc")),
            (InputString::of(CurrentRequest::get()->request, "shoulder_problems")),
            (InputString::of(CurrentRequest::get()->request, "elbow_problems")),
            (InputString::of(CurrentRequest::get()->request, "wrist_problems")),
            (InputString::of(CurrentRequest::get()->request, "hand_problems")),
            (InputString::of(CurrentRequest::get()->request, "hip_problems")),
            (InputString::of(CurrentRequest::get()->request, "knee_problems")),
            (InputString::of(CurrentRequest::get()->request, "ankle_problems")),
            (InputString::of(CurrentRequest::get()->request, "foot_problems")),
            (InputString::of(CurrentRequest::get()->request, "insulin_dependent_diabetes")),
            (InputString::of(CurrentRequest::get()->request, "noninsulin_dependent_diabetes")),
            (InputString::of(CurrentRequest::get()->request, "hypothyroidism")),
            (InputString::of(CurrentRequest::get()->request, "hyperthyroidism")),
            (InputString::of(CurrentRequest::get()->request, "cushing_syndrom")),
            (InputString::of(CurrentRequest::get()->request, "addison_syndrom")),
            (InputString::of(CurrentRequest::get()->request, "additional_notes")),
            $formId
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
