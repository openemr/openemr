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
    sqlStatement(
        "UPDATE form_sdoh set pid = ?,
            groupname=?,
            user=?,
            authorized=?,
            activity=1,
            date = NOW(),
education=? ,
disability=? ,
housing=? ,
housingotherinput=? ,
workfulltime=? ,
workparttime=? ,
worktemporary=? ,
workseasonal=? ,
worklooking=? ,
workretired=? ,
workdisabled=? ,
workstudent=? ,
worknotemployed=? ,
worknotans=? ,
workhours=? ,
hhincome=? ,
hhsize=? ,
careno=? ,
careunder5=? ,
care5to12=? ,
careover12=? ,
carespecneeds=? ,
caredisabled=? ,
careelderly=? ,
careother=? ,
careotherinput=? ,
debtno=? ,
debtmedical=? ,
debtcreditcards=? ,
debtrent=? ,
debtstudentloans=? ,
debttaxes=? ,
debtlegal=? ,
debtcar=? ,
debtutilities=? ,
debtother=? ,
debtotherinput=? ,
moneyno=? ,
moneyfood=? ,
moneymedical=? ,
moneychildcare=? ,
moneyutilities=? ,
moneyphone=? ,
moneyrent=? ,
moneytransportation=? ,
moneyclothing=? ,
moneyeducation=? ,
moneyother=? ,
moneyotherinput=? ,
transportationno=? ,
transportmedical=? ,
transportfood=? ,
transportwork=? ,
transportschool=? ,
transportfamily=? ,
transportother=? ,
transportotherinput=? ,
medicalno=? ,
medicalnoinsurance=? ,
medicalcopay=? ,
medicalnotcovered=? ,
medicalwork=? ,
medicalnoprovider=? ,
medicalunderstand=? ,
medicaltrust=? ,
medicalchildcare=? ,
medicalother=? ,
medicalotherinput=? ,
dentist=? ,
dentistotherinput=? ,
social=? ,
stress=? ,
stressno=? ,
stressdeath=? ,
stressdivorce=? ,
stressjob=? ,
stressmoved=? ,
stressillness=? ,
stressvictim=? ,
stresswitness=? ,
stresslegal=? ,
stresshomeless=? ,
stressincarcerated=? ,
stressbankruptcy=? ,
stressmarriage=? ,
stressbirth=? ,
stressadultchild=? ,
stressother=? ,
stressotherinput=? ,
safety=? ,
partnersafety=? ,
female=? ,
addiction=? ,
armedservices=? ,
refugee=? ,
discrimno=? ,
discrimrace=? ,
discrimgender=? ,
discrimsexpref=? ,
discrimgenexp=? ,
discrimreligion=? ,
discrimdisability=? ,
discrimage=? ,
discrimweight=? ,
discrimses=? ,
discrimedu=? ,
discrimmarital=? ,
discrimcitizen=? ,
discrimaccent=? ,
discrimcriminalhist=? ,
discrimother=? ,
discrimotherinput=? ,
displaceno=? ,
displacework=? ,
displacehousing=? ,
displacehealth=? ,
displacelaw=? ,
displaceedu=? ,
displacepublic=? ,
displaceclubs=? ,
displacegovt=? ,
displacefinance=? ,
displaceother=? ,
displaceotherinput=? ,
contact=? ,
contactotherinput=? ,
totalscore=? ,
additional_notes=?
WHERE id=?",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            (InputString::of(CurrentRequest::get()->request, "education")),
        (InputString::of(CurrentRequest::get()->request, "disability")),
        (InputString::of(CurrentRequest::get()->request, "housing")),
        (InputString::of(CurrentRequest::get()->request, "housingotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "workfulltime")),
        (InputString::of(CurrentRequest::get()->request, "workparttime")),
        (InputString::of(CurrentRequest::get()->request, "worktemporary")),
        (InputString::of(CurrentRequest::get()->request, "workseasonal")),
        (InputString::of(CurrentRequest::get()->request, "worklooking")),
        (InputString::of(CurrentRequest::get()->request, "workretired")),
        (InputString::of(CurrentRequest::get()->request, "workdisabled")),
        (InputString::of(CurrentRequest::get()->request, "workstudent")),
        (InputString::of(CurrentRequest::get()->request, "worknotemployed")),
        (InputString::of(CurrentRequest::get()->request, "worknotans")),
        (InputString::of(CurrentRequest::get()->request, "workhours")),
        (InputString::of(CurrentRequest::get()->request, "hhincome")),
        (InputString::of(CurrentRequest::get()->request, "hhsize")),
        (InputString::of(CurrentRequest::get()->request, "careno")),
        (InputString::of(CurrentRequest::get()->request, "careunder5")),
        (InputString::of(CurrentRequest::get()->request, "care5to12")),
        (InputString::of(CurrentRequest::get()->request, "careover12")),
        (InputString::of(CurrentRequest::get()->request, "carespecneeds")),
        (InputString::of(CurrentRequest::get()->request, "caredisabled")),
        (InputString::of(CurrentRequest::get()->request, "careelderly")),
        (InputString::of(CurrentRequest::get()->request, "careother")),
        (InputString::of(CurrentRequest::get()->request, "careotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "debtno")),
        (InputString::of(CurrentRequest::get()->request, "debtmedical")),
        (InputString::of(CurrentRequest::get()->request, "debtcreditcards")),
        (InputString::of(CurrentRequest::get()->request, "debtrent")),
        (InputString::of(CurrentRequest::get()->request, "debtstudentloans")),
        (InputString::of(CurrentRequest::get()->request, "debttaxes")),
        (InputString::of(CurrentRequest::get()->request, "debtlegal")),
        (InputString::of(CurrentRequest::get()->request, "debtcar")),
        (InputString::of(CurrentRequest::get()->request, "debtutilities")),
        (InputString::of(CurrentRequest::get()->request, "debtother")),
        (InputString::of(CurrentRequest::get()->request, "debtotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "moneyno")),
        (InputString::of(CurrentRequest::get()->request, "moneyfood")),
        (InputString::of(CurrentRequest::get()->request, "moneymedical")),
        (InputString::of(CurrentRequest::get()->request, "moneychildcare")),
        (InputString::of(CurrentRequest::get()->request, "moneyutilities")),
        (InputString::of(CurrentRequest::get()->request, "moneyphone")),
        (InputString::of(CurrentRequest::get()->request, "moneyrent")),
        (InputString::of(CurrentRequest::get()->request, "moneytransportation")),
        (InputString::of(CurrentRequest::get()->request, "moneyclothing")),
        (InputString::of(CurrentRequest::get()->request, "moneyeducation")),
        (InputString::of(CurrentRequest::get()->request, "moneyother")),
        (InputString::of(CurrentRequest::get()->request, "moneyotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "transportationno")),
        (InputString::of(CurrentRequest::get()->request, "transportmedical")),
        (InputString::of(CurrentRequest::get()->request, "transportfood")),
        (InputString::of(CurrentRequest::get()->request, "transportwork")),
        (InputString::of(CurrentRequest::get()->request, "transportschool")),
        (InputString::of(CurrentRequest::get()->request, "transportfamily")),
        (InputString::of(CurrentRequest::get()->request, "transportother")),
        (InputString::of(CurrentRequest::get()->request, "transportotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "medicalno")),
        (InputString::of(CurrentRequest::get()->request, "medicalnoinsurance")),
        (InputString::of(CurrentRequest::get()->request, "medicalcopay")),
        (InputString::of(CurrentRequest::get()->request, "medicalnotcovered")),
        (InputString::of(CurrentRequest::get()->request, "medicalwork")),
        (InputString::of(CurrentRequest::get()->request, "medicalnoprovider")),
        (InputString::of(CurrentRequest::get()->request, "medicalunderstand")),
        (InputString::of(CurrentRequest::get()->request, "medicaltrust")),
        (InputString::of(CurrentRequest::get()->request, "medicalchildcare")),
        (InputString::of(CurrentRequest::get()->request, "medicalother")),
        (InputString::of(CurrentRequest::get()->request, "medicalotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "dentist")),
        (InputString::of(CurrentRequest::get()->request, "dentistotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "social")),
        (InputString::of(CurrentRequest::get()->request, "stress")),
        (InputString::of(CurrentRequest::get()->request, "stressno")),
        (InputString::of(CurrentRequest::get()->request, "stressdeath")),
        (InputString::of(CurrentRequest::get()->request, "stressdivorce")),
        (InputString::of(CurrentRequest::get()->request, "stressjob")),
        (InputString::of(CurrentRequest::get()->request, "stressmoved")),
        (InputString::of(CurrentRequest::get()->request, "stressillness")),
        (InputString::of(CurrentRequest::get()->request, "stressvictim")),
        (InputString::of(CurrentRequest::get()->request, "stresswitness")),
        (InputString::of(CurrentRequest::get()->request, "stresslegal")),
        (InputString::of(CurrentRequest::get()->request, "stresshomeless")),
        (InputString::of(CurrentRequest::get()->request, "stressincarcerated")),
        (InputString::of(CurrentRequest::get()->request, "stressbankruptcy")),
        (InputString::of(CurrentRequest::get()->request, "stressmarriage")),
        (InputString::of(CurrentRequest::get()->request, "stressbirth")),
        (InputString::of(CurrentRequest::get()->request, "stressadultchild")),
        (InputString::of(CurrentRequest::get()->request, "stressother")),
        (InputString::of(CurrentRequest::get()->request, "stressotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "safety")),
        (InputString::of(CurrentRequest::get()->request, "partnersafety")),
        (InputString::of(CurrentRequest::get()->request, "female")),
        (InputString::of(CurrentRequest::get()->request, "addiction")),
        (InputString::of(CurrentRequest::get()->request, "armedservices")),
        (InputString::of(CurrentRequest::get()->request, "refugee")),
        (InputString::of(CurrentRequest::get()->request, "discrimno")),
        (InputString::of(CurrentRequest::get()->request, "discrimrace")),
        (InputString::of(CurrentRequest::get()->request, "discrimgender")),
        (InputString::of(CurrentRequest::get()->request, "discrimsexpref")),
        (InputString::of(CurrentRequest::get()->request, "discrimgenexp")),
        (InputString::of(CurrentRequest::get()->request, "discrimreligion")),
        (InputString::of(CurrentRequest::get()->request, "discrimdisability")),
        (InputString::of(CurrentRequest::get()->request, "discrimage")),
        (InputString::of(CurrentRequest::get()->request, "discrimweight")),
        (InputString::of(CurrentRequest::get()->request, "discrimses")),
        (InputString::of(CurrentRequest::get()->request, "discrimedu")),
        (InputString::of(CurrentRequest::get()->request, "discrimmarital")),
        (InputString::of(CurrentRequest::get()->request, "discrimcitizen")),
        (InputString::of(CurrentRequest::get()->request, "discrimaccent")),
        (InputString::of(CurrentRequest::get()->request, "discrimcriminalhist")),
        (InputString::of(CurrentRequest::get()->request, "discrimother")),
        (InputString::of(CurrentRequest::get()->request, "discrimotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "displaceno")),
            (InputString::of(CurrentRequest::get()->request, "displacework")),
        (InputString::of(CurrentRequest::get()->request, "displacehousing")),
        (InputString::of(CurrentRequest::get()->request, "displacehealth")),
        (InputString::of(CurrentRequest::get()->request, "displacelaw")),
        (InputString::of(CurrentRequest::get()->request, "displaceedu")),
        (InputString::of(CurrentRequest::get()->request, "displacepublic")),
        (InputString::of(CurrentRequest::get()->request, "displaceclubs")),
        (InputString::of(CurrentRequest::get()->request, "displacegovt")),
        (InputString::of(CurrentRequest::get()->request, "displacefinance")),
        (InputString::of(CurrentRequest::get()->request, "displaceother")),
        (InputString::of(CurrentRequest::get()->request, "displaceotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "contact")),
        (InputString::of(CurrentRequest::get()->request, "contactotherinput") ?? ''),
        (InputString::of(CurrentRequest::get()->request, "totalscore")),
        (InputString::of(CurrentRequest::get()->request, "additional_notes")),
            $formId
        ]
    );
}

if ($patientPortalSession || $patientPortalOther) {
    echo CoreFormToPortalUtility::formPatientPortalPostSave($formid);
} else {
    formHeader("Redirecting....");
    formJump();
    formFooter();
}
