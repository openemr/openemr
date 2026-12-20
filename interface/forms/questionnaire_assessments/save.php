<?php

/**
 * Save or register a FHIR Questionnaire encounter assessment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2022-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\CoreFormToPortalUtility;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\FormQuestionnaireAssessment;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;
use OpenEMR\Services\Questionnaire\Observation\QuestionnaireObservationExtraction;
use OpenEMR\Services\Questionnaire\QuestionnaireAvailabilityService;
use OpenEMR\Services\Questionnaire\QuestionnaireEncounterFiling;
use OpenEMR\Services\Questionnaire\QuestionnaireSurface;
use OpenEMR\Services\QuestionnaireResponseService;
use OpenEMR\Services\QuestionnaireService;
use OpenEMR\Tabs\PatientTabs\PatientTabGuard;

require_once(__DIR__ . '/../../../vendor/autoload.php');
$isPortal = CoreFormToPortalUtility::isPatientPortalSession($_GET);
if ($isPortal) {
    $ignoreAuth_onsite_portal = true;
}
$patientPortalOther = CoreFormToPortalUtility::isPatientPortalOther($_GET);

require_once(__DIR__ . '/../../globals.php');

$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$nonNegativeInt = static function (mixed $value): ?int {
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }

    if (!is_string($value) || $value === '' || !ctype_digit($value)) {
        return null;
    }

    $validated = filter_var($value, FILTER_VALIDATE_INT);
    return is_int($validated) && $validated >= 0 ? $validated : null;
};
$formIdInput = filter_input(INPUT_GET, 'form_id', FILTER_VALIDATE_INT);
$formid = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;
$modeInput = filter_input(INPUT_GET, 'mode', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);
$mode = is_string($modeInput) ? $modeInput : '';
$formNameInput = filter_input(INPUT_POST, 'form_name', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);
$formName = is_string($formNameInput) ? $formNameInput : '';
$questionnaireJson = $_POST['questionnaire'] ?? '';
$questionnaireResponseJson = $_POST['questionnaire_response'] ?? '';
$responseMetaInput = $_POST['response_meta'] ?? null;
$responseMeta = is_string($responseMetaInput) ? $responseMetaInput : '';
$category = $_POST['category'] ?? null;
$qid = null;
$qrid = null;
$isRegistering = isset($_POST['save_registry']);

unset($_POST['select_item']);

if ($isPortal && $mode === 'update' && $formid > 0) {
    CoreFormToPortalUtility::confirmFormBootstrapPatient(
        $isPortal,
        $formid,
        'questionnaire_assessments',
        $nonNegativeInt($session->get('pid', 0)) ?? 0
    );
}
if (($_REQUEST['formOrigin'] ?? null) == 2) {
    $encounter = 0;
}
// Staff save under the same form ACL the questionnaire page checks.
if (!$isPortal && !AclMain::aclCheckForm('questionnaire_assessments')) {
    AccessDeniedHelper::deny('questionnaire_assessments/save.php: questionnaire_assessments form ACL not granted');
}
// Every staff save of an existing form is checked. Auditing from the Portal Dashboard (with the
// portal ACL that dashboard requires): the response and the form row belong to the document's
// patient and the form's own encounter, not to whichever chart and encounter are open (if any),
// and the session is left as it is. Otherwise the form must be the session patient's own.
$auditForm = null;
if (!$isPortal && $formid > 0) {
    if ($patientPortalOther && $mode === 'update' && AclMain::aclCheckCore('patientportal', 'portal')) {
        $auditForm = CoreFormToPortalUtility::questionnaireDocumentForm($formid);
    }
    if ($auditForm === null) {
        EncounterFormAccess::assertFormBelongsToSessionPatient($formid, 'questionnaire_assessments');
    } elseif ($auditForm->locked) {
        AccessDeniedHelper::deny('questionnaire_assessments/save.php: the portal document holding this form is locked');
    } else {
        $pid = $auditForm->pid;
        $encounter = $auditForm->encounter;
    }
}
// Staff auditing a portal questionnaire that is in no encounter may file it into one of the
// patient's encounters. The answers are saved where the form is (in no encounter); filing then
// moves the form and its response together, or neither when the form was filed meanwhile.
$fileInEncounter = null;
$auditEncounterInput = CurrentRequest::get()->request->all()['audit_encounter'] ?? null;
if ($auditForm !== null && $auditForm->encounter === 0 && is_string($auditEncounterInput) && $auditEncounterInput !== '') {
    $chosenEncounter = $nonNegativeInt($auditEncounterInput) ?? 0;
    if ($chosenEncounter <= 0 || !(new QuestionnaireEncounterFiling())->canFileIn($auditForm->pid, $chosenEncounter)) {
        die(xlt('That encounter could not be found.'));
    }
    $fileInEncounter = $chosenEncounter;
}

if ($mode !== 'new' && !$isRegistering) {
    $responseService = new QuestionnaireResponseService();
    try {
        if ($responseMeta !== '') {
            $questionnaireResponseJson = $responseService->insertResponseMetaData(
                $questionnaireResponseJson,
                $responseMeta
            );
        }

        $savedResponse = $responseService->saveQuestionnaireResponse(
            $questionnaireResponseJson,
            $pid,
            $encounter,
            null,
            null,
            $questionnaireJson,
            null,
            null,
            true
        );
        $_POST['response_id'] = $savedResponse['response_id'] ?? null;
        $qrid = $_POST['response_id'];

        if ($responseMeta === '' || $savedResponse['new']) {
            $saved = $responseService->fetchQuestionnaireResponseById(
                $savedResponse['id'],
                $savedResponse['response_id'] ?? null
            );
            $responseMeta = $responseService->extractResponseMetaData(
                $saved['questionnaire_response'] ?? '',
                true
            );
            $_POST['response_meta'] = $responseMeta;
            $_POST['response_id'] = $saved['response_id'] ?? $_POST['response_id'];
            $qrid = $_POST['response_id'];
        }
    } catch (\Throwable $e) {
        ServiceContainer::getLogger()->error(
            'QuestionnaireResponse save failed; using backed up form answers.',
            ['exception' => $e]
        );
        echo '<p>' . xlt('Questionnaire Response save failed.') . '<br /><h3>'
            . xlt('Will attempt to save using backed up answers.') . '</h3></p>';
    }
}

if ($isRegistering) {
    unset($_POST['save_registry']);
    $check = sqlQuery(
        'SELECT `id` FROM `registry` WHERE `directory` = ? AND `name` = ? AND `form_foreign_id` > 0',
        ['questionnaire_assessments', $formName]
    );

    if (empty($check['id'])) {
        $availability = new QuestionnaireAvailabilityService(SessionWrapperFactory::getInstance(), EventAuditLogger::getInstance(), ServiceContainer::getLogger());
        $questionnaireService = new QuestionnaireService(null, $availability);
        try {
            $formForeignId = $questionnaireService->saveQuestionnaireResource(
                $questionnaireJson,
                $formName,
                null,
                null,
                null,
                'encounter',
                is_string($category) ? $category : null
            );
            $qid = $formForeignId;
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error(
                'Questionnaire registration failed.',
                ['exception' => $e]
            );
            die(xlt('New Questionnaire insert failed.'));
        }

        $registrySql = 'INSERT INTO `registry` SET '
            . '`name` = ?, `state` = ?, `directory` = ?, `sql_run` = ?, '
            . '`unpackaged` = ?, `category` = ?, `date` = NOW(), `form_foreign_id` = ?';
        sqlInsert(
            $registrySql,
            [$formName, 1, 'questionnaire_assessments', 1, 1, 'Questionnaires', $formForeignId]
        );

        // Registering the form is what makes this questionnaire an encounter form, so it
        // is also what has to create its encounter assignment. Which questionnaires an
        // encounter may offer is answered by content_assignments, and saving the resource
        // only assigns the dashboard surface -- so without this the questionnaire is
        // registered and then immediately filtered back out of the encounter form menu.
        $registeredQuestionnaireId = is_numeric($formForeignId) ? (int)$formForeignId : 0;
        if ($registeredQuestionnaireId > 0) {
            $availability->assignDefault($registeredQuestionnaireId, QuestionnaireSurface::Encounter);
        }
    } else {
        $msg = "<br /><br /><div><h3 style='color: red;font-weight: normal;'>"
            . xlt('Error. Form already registered! Redirecting back to form.')
            . "</h3></div><script>setTimeout(() => {history.back();}, 4000)</script>";
        die($msg);
    }

    formHeader('Redirecting....');
    formJump();
    formFooter();
}

if ($formid === 0) {
    // New encounter form: persist via Stephen's typed BaseForm abstraction
    // (FormService::saveEncounterForm) instead of the procedural formSubmit() + addForm().
    // This writes the form_questionnaire_assessments row and the forms registry row in one call.
    $activityInput = filter_input(INPUT_POST, 'activity', FILTER_VALIDATE_INT);
    $copyrightInput = $_POST['copyright'] ?? null;
    $questionnaireIdInput = filter_input(INPUT_POST, 'questionnaire_id', FILTER_VALIDATE_INT);

    $form = new FormQuestionnaireAssessment();
    $form->setEncounter($encounter);
    $form->setPid($pid);
    $form->setAuthorized($userauthorized);
    $form->setFormName($formName);
    $form->setResponseId($qrid);
    $form->setResponseMeta($responseMeta !== '' ? $responseMeta : null);
    $form->setQuestionnaire(is_string($questionnaireJson) && $questionnaireJson !== '' ? $questionnaireJson : null);
    $form->setQuestionnaireResponse(is_string($questionnaireResponseJson) && $questionnaireResponseJson !== '' ? $questionnaireResponseJson : null);
    if (is_int($questionnaireIdInput) && $questionnaireIdInput > 0) {
        $form->setQuestionnaireId((string) $questionnaireIdInput);
    }
    if (is_int($activityInput)) {
        $form->setActivity($activityInput);
    }
    if (is_string($copyrightInput) && $copyrightInput !== '') {
        $form->setCopyright($copyrightInput);
    }

    $savedForm = (new FormService())->saveEncounterForm($form);
    $formid = $nonNegativeInt($savedForm->getFormId()) ?? 0;
} else {
    CoreFormToPortalUtility::confirmFormBootstrapPatient(
        $isPortal,
        $formid,
        'questionnaire_assessments',
        $nonNegativeInt($session->get('pid', 0)) ?? 0
    );
    $formUpdateData = filter_input_array(INPUT_POST, FILTER_UNSAFE_RAW);
    unset($formUpdateData['select_item'], $formUpdateData['save_registry'], $formUpdateData['audit_encounter']);
    // filter_input_array() reads the raw post, which still has the patient tab routing
    // fields interface/globals.php took out of $_POST; they are no columns.
    foreach (PatientTabGuard::ROUTING_FIELDS as $routingField) {
        unset($formUpdateData[$routingField]);
    }
    $formUpdateData['response_id'] = $qrid;
    $formUpdateData['response_meta'] = $responseMeta;
    formUpdate('form_questionnaire_assessments', $formUpdateData, $formid, $userauthorized, $auditForm?->pid);
    if ($fileInEncounter !== null) {
        // The encounter was checked above and the form is the document's own, waiting for one;
        // a failure here (the form filed by another save meanwhile) changes nothing and is left
        // to the global error handler to log.
        (new QuestionnaireEncounterFiling())->fileForm($formid, $auditForm->pid, $fileInEncounter);
        $encounter = $fileInEncounter;
    }
}

// Staff saving answers, or charting or auditing a portal questionnaire, accept them into the
// chart, so the observations the questionnaire asks for are recorded. A patient's own portal
// save records nothing until staff audit it.
$savedResponseId = is_array($savedResponse ?? null) ? $nonNegativeInt($savedResponse['id'] ?? null) : null;
if (!$isPortal && $savedResponseId !== null && $savedResponseId > 0) {
    $recordedPid = $auditForm->pid ?? $nonNegativeInt($pid) ?? 0;
    $recordedBy = $session->get('authUser');
    // In a transaction of its own, after the answers are saved. A failure is not caught: it
    // rolls back only the recording and reaches the global handler, which logs it and shows an
    // error, so staff know the chart did not take the answers. Saving again records them.
    QueryUtils::inTransaction(fn(): int => (new QuestionnaireObservationExtraction())
        ->record($savedResponseId, $recordedPid, is_string($recordedBy) ? $recordedBy : ''));
}

if ($isPortal || $patientPortalOther) {
    echo CoreFormToPortalUtility::formQuestionnairePortalPostSave($formid, $qid, $qrid, $encounter);
} else {
    formHeader('Redirecting....');
    formJump();
    formFooter();
}
