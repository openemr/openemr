<?php

/**
 * sdoh form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Char Miller <charjmiller@gmail.com>
 * @copyright Copyright (c) 2022 Char Miller <charjmiller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\CoreFormToPortalUtility;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

// block of code to securely support use by the patient portal
// Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../../../vendor/autoload.php");
$patientPortalSession = CoreFormToPortalUtility::isPatientPortalSession(CurrentRequest::get()->query);
if ($patientPortalSession) {
    $ignoreAuth_onsite_portal = true;
}
$patientPortalOther = CoreFormToPortalUtility::isPatientPortalOther(CurrentRequest::get()->query);

require_once(__DIR__ . "/../../globals.php");

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();


$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$formIdInput = InputInt::of(CurrentRequest::get()->query, 'id');
$formId = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;

if (!$encounter) {
    $encounter = date("Ymd");
}

$formid = null;
if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit("form_sdoh", $_POST, '', $userauthorized);
    (new FormService())->addForm($encounter, "Social Screening Tool", $newid, "sdoh", $pid, $userauthorized);
    $formid = $newid;
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'sdoh');
    // if running from patient portal, then below will ensure patient can only see their forms
    CoreFormToPortalUtility::confirmFormBootstrapPatient($patientPortalSession, $formId, 'sdoh', $session->get('pid'));
    if (!$patientPortalSession) {
        EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'sdoh');
    }
    $formid = $formId;
    $post = CurrentRequest::get()->request;
    $answerFields = [
        'education', 'disability', 'housing',
        'workfulltime', 'workparttime', 'worktemporary', 'workseasonal', 'worklooking', 'workretired',
        'workdisabled', 'workstudent', 'worknotemployed', 'worknotans', 'workhours',
        'hhincome', 'hhsize',
        'careno', 'careunder5', 'care5to12', 'careover12', 'carespecneeds', 'caredisabled', 'careelderly', 'careother',
        'debtno', 'debtmedical', 'debtcreditcards', 'debtrent', 'debtstudentloans', 'debttaxes', 'debtlegal',
        'debtcar', 'debtutilities', 'debtother',
        'moneyno', 'moneyfood', 'moneymedical', 'moneychildcare', 'moneyutilities', 'moneyphone', 'moneyrent',
        'moneytransportation', 'moneyclothing', 'moneyeducation', 'moneyother',
        'transportationno', 'transportmedical', 'transportfood', 'transportwork', 'transportschool',
        'transportfamily', 'transportother',
        'medicalno', 'medicalnoinsurance', 'medicalcopay', 'medicalnotcovered', 'medicalwork', 'medicalnoprovider',
        'medicalunderstand', 'medicaltrust', 'medicalchildcare', 'medicalother',
        'dentist', 'social',
        'stress', 'stressno', 'stressdeath', 'stressdivorce', 'stressjob', 'stressmoved', 'stressillness',
        'stressvictim', 'stresswitness', 'stresslegal', 'stresshomeless', 'stressincarcerated', 'stressbankruptcy',
        'stressmarriage', 'stressbirth', 'stressadultchild', 'stressother',
        'safety', 'partnersafety', 'female', 'addiction', 'armedservices', 'refugee',
        'discrimno', 'discrimrace', 'discrimgender', 'discrimsexpref', 'discrimgenexp', 'discrimreligion',
        'discrimdisability', 'discrimage', 'discrimweight', 'discrimses', 'discrimedu', 'discrimmarital',
        'discrimcitizen', 'discrimaccent', 'discrimcriminalhist', 'discrimother',
        'displaceno', 'displacework', 'displacehousing', 'displacehealth', 'displacelaw', 'displaceedu',
        'displacepublic', 'displaceclubs', 'displacegovt', 'displacefinance', 'displaceother',
        'contact', 'totalscore', 'additional_notes',
    ];
    // The text beside each "other" choice saves as an empty string, not null, when it is missing.
    $otherTextFields = [
        'housingotherinput', 'careotherinput', 'debtotherinput', 'moneyotherinput', 'transportotherinput',
        'medicalotherinput', 'dentistotherinput', 'stressotherinput', 'discrimotherinput', 'displaceotherinput',
        'contactotherinput',
    ];
    formUpdate(
        'form_sdoh',
        [...InputString::allOf($post, $answerFields), ...InputString::allOf($post, $otherTextFields, '')],
        $formId,
        $userauthorized
    );
}

if ($patientPortalSession || $patientPortalOther) {
    echo CoreFormToPortalUtility::formPatientPortalPostSave($formid);
} else {
    formHeader("Redirecting....");
    formJump();
    formFooter();
}
