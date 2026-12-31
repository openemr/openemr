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
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$formIdInput = InputInt::of(CurrentRequest::get()->query, 'id');
$formId = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;

EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'reviewofs');

if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit("form_reviewofs", $_POST, $formId, $userauthorized);
    (new FormService())->addForm($encounter, "Review of Systems Checks", $newid, "reviewofs", $pid, $userauthorized);
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'reviewofs');
    $fields = [
        'fever', 'chills', 'night_sweats', 'weight_loss', 'poor_appetite', 'insomnia', 'fatigued', 'depressed',
        'hyperactive', 'exposure_to_foreign_countries', 'cataracts', 'cataract_surgery', 'glaucoma',
        'double_vision', 'blurred_vision', 'poor_hearing', 'headaches', 'ringing_in_ears', 'bloody_nose',
        'sinusitis', 'sinus_surgery', 'dry_mouth', 'strep_throat', 'tonsillectomy', 'swollen_lymph_nodes',
        'throat_cancer', 'throat_cancer_surgery', 'heart_attack', 'irregular_heart_beat', 'chest_pains',
        'shortness_of_breath', 'high_blood_pressure', 'heart_failure', 'poor_circulation', 'vascular_surgery',
        'cardiac_catheterization', 'coronary_artery_bypass', 'heart_transplant', 'stress_test', 'emphysema',
        'chronic_bronchitis', 'interstitial_lung_disease', 'shortness_of_breath_2', 'lung_cancer',
        'lung_cancer_surgery', 'pheumothorax', 'stomach_pains', 'peptic_ulcer_disease', 'gastritis',
        'endoscopy', 'polyps', 'colonoscopy', 'colon_cancer', 'colon_cancer_surgery', 'ulcerative_colitis',
        'crohns_disease', 'appendectomy', 'divirticulitis', 'divirticulitis_surgery', 'gall_stones',
        'cholecystectomy', 'hepatitis', 'cirrhosis_of_the_liver', 'splenectomy', 'kidney_failure',
        'kidney_stones', 'kidney_cancer', 'kidney_infections', 'bladder_infections', 'bladder_cancer',
        'prostate_problems', 'prostate_cancer', 'kidney_transplant', 'sexually_transmitted_disease',
        'burning_with_urination', 'discharge_from_urethra', 'rashes', 'infections', 'ulcerations', 'pemphigus',
        'herpes', 'osetoarthritis', 'rheumotoid_arthritis', 'lupus', 'ankylosing_sondlilitis', 'swollen_joints',
        'stiff_joints', 'broken_bones', 'neck_problems', 'back_problems', 'back_surgery', 'scoliosis',
        'herniated_disc', 'shoulder_problems', 'elbow_problems', 'wrist_problems', 'hand_problems',
        'hip_problems', 'knee_problems', 'ankle_problems', 'foot_problems', 'insulin_dependent_diabetes',
        'noninsulin_dependent_diabetes', 'hypothyroidism', 'hyperthyroidism', 'cushing_syndrom',
        'addison_syndrom', 'additional_notes',
    ];
    formUpdate('form_reviewofs', InputString::allOf(CurrentRequest::get()->request, $fields), $formId, $userauthorized);
}

formHeader("Redirecting....");
formJump();
formFooter();
