<?php

/**
 * FHIR Questionnaire encounter assessment form.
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
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Questionnaire\QuestionnaireEncounterFiling;
use OpenEMR\Services\QuestionnaireResponseService;
use OpenEMR\Services\QuestionnaireService;

// Need access to classes before globals.php so portal session context can be resolved.
require_once(__DIR__ . '/../../../vendor/autoload.php');
$isPortal = CoreFormToPortalUtility::isPatientPortalSession(CurrentRequest::get()->query);
if ($isPortal) {
    $ignoreAuth_onsite_portal = true;
}
$patientPortalOther = CoreFormToPortalUtility::isPatientPortalOther(CurrentRequest::get()->query);

require_once(__DIR__ . '/../../globals.php');

$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');

require_once($srcdir . '/options.inc.php');

$questionnaireService = new QuestionnaireService();
$responseService = new QuestionnaireResponseService();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$scalarString = static function (mixed $value, string $default = ''): string {
    if (is_string($value)) {
        return $value;
    }

    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    return $default;
};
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
$questionnaireForm = $_GET['questionnaire_form'] ?? null;
$repositoryItem = InputString::of(CurrentRequest::get()->request, 'select_item');
$isModule = ($_REQUEST['formOrigin'] ?? null) == 2;
$isDashboard = ($_REQUEST['formOrigin'] ?? null) == 1;
$mode = $scalarString($mode ?? 'new', 'new');
$formid = $nonNegativeInt($form_id ?? 0) ?? 0;
$form = [];
$q = [];
$qList = [];
$questionnaireJson = '';
$questionnaireResponseJson = '';
$formName = '';
$category = 'survey';
$copyright = '';

if ($isModule || $isPortal) {
    $questionnaireForm = $_GET['formname'] ?? $questionnaireForm;
}

// An authenticated portal session authorizes the patient through the portal mechanism
// ($ignoreAuth_onsite_portal), so the staff encounter-form ACL is applied only on the
// staff/EHR path. Every questionnaire is a questionnaire_assessments form, so that is the
// ACL checked; formname (a questionnaire name or id on a dashboard launch) must not pick it.
if (!$isPortal && !AclMain::aclCheckForm('questionnaire_assessments')) {
    $registryEntry = getRegistryEntryByDirectory('questionnaire_assessments', 'name');
    $registryName = is_array($registryEntry) ? ($registryEntry['name'] ?? '') : '';
    $formLabel = xl_form_title($registryName);
    $formLabel = $formLabel !== '' ? $scalarString($formLabel) : 'questionnaire_assessments';
    AccessDeniedHelper::denyWithTemplate('ACL check failed for form: ' . $formLabel, $formLabel);
}
// The portal document form staff are auditing, once verified; null otherwise.
$auditForm = null;

try {
    if (!empty($_GET['id'])) {
        $mode = 'update';
        $formid = $nonNegativeInt($_GET['id']) ?? 0;

        if (($_REQUEST['formOrigin'] ?? null) == 1 && !$isPortal) {
            $fetchedForm = sqlQuery(
                'SELECT * FROM `form_questionnaire_assessments` WHERE `id` = ? AND `activity` = 1 LIMIT 1',
                [$formid]
            );
            $form = $fetchedForm;
        } else {
            $fetchedForm = formFetch('form_questionnaire_assessments', $formid);
            $form = $fetchedForm;
        }

        // formFetch() answers false, not [], for a form outside the session patient.
        if (!is_array($form) || $form === []) {
            throw new RuntimeException(xlt('Can not find encounter form.'));
        }

        CoreFormToPortalUtility::confirmFormBootstrapPatient(
            $isPortal,
            $formid,
            'questionnaire_assessments',
            $nonNegativeInt($session->get('pid', 0)) ?? 0
        );

        // Staff auditing a portal document from the Portal Dashboard may have no chart open;
        // the form is reachable there only as the document's own (see questionnaireDocumentForm()).
        // Auditing is a Portal Dashboard task, so it takes the portal ACL that dashboard requires.
        if (!$isPortal && $patientPortalOther && AclMain::aclCheckCore('patientportal', 'portal')) {
            $auditForm = CoreFormToPortalUtility::questionnaireDocumentForm($formid);
        }
        if (!$isPortal && $auditForm === null) {
            EncounterFormAccess::assertFormBelongsToSessionPatient($formid, 'questionnaire_assessments');
        }

        $questionnaireJson = is_string($form['questionnaire'] ?? null)
            ? $form['questionnaire']
            : '';
        $questionnaireResponseJson = is_string($form['questionnaire_response'] ?? null)
            ? $form['questionnaire_response']
            : '';

        $responseId = is_string($form['response_id'] ?? null) ? $form['response_id'] : '';
        if ($responseId !== '') {
            $response = $responseService->fetchQuestionnaireResponseByResponseId($responseId);
            if ($response !== []) {
                $questionnaireResponseJson = is_string($response['questionnaire_response'] ?? null)
                    ? $response['questionnaire_response']
                    : $questionnaireResponseJson;
                $form['response_id'] = $response['response_id'] ?? $responseId;
            }
        }

        $formName = $scalarString($form['form_name'] ?? null);
        $category = $scalarString($form['category'] ?? null, 'survey');
        $copyright = $scalarString($form['copyright'] ?? null);
    }

    if (empty($formid) && !empty($questionnaireForm) && $questionnaireForm !== 'New Questionnaire') {
        if ($isPortal || $isModule) {
            $questionnaireId = $nonNegativeInt($questionnaireForm);
            $fetchedQuestionnaire = $questionnaireId !== null
                ? $questionnaireService->fetchQuestionnaireById($questionnaireId)
                : $questionnaireService->fetchQuestionnaireResource($scalarString($questionnaireForm));
        } else {
            $fetchedQuestionnaire = $questionnaireService->fetchEncounterQuestionnaireForm($questionnaireForm);
        }
        $q = $fetchedQuestionnaire;

        $questionnaireJson = is_string($q['questionnaire'] ?? null) ? $q['questionnaire'] : '';
        $mode = 'new_form';
        $formName = $scalarString($q['name'] ?? null);
        $category = $scalarString($q['category'] ?? null, 'survey');
    }

    $repositoryItemId = $nonNegativeInt($repositoryItem);
    if ($repositoryItemId !== null && $repositoryItemId > 0 && $questionnaireForm === 'New Questionnaire') {
        $fetchedQuestionnaire = $questionnaireService->fetchQuestionnaireById($repositoryItemId);
        $q = $fetchedQuestionnaire;
        $questionnaireJson = is_string($q['questionnaire'] ?? null) ? $q['questionnaire'] : '';
        $formName = $scalarString($q['name'] ?? null);
        $category = $scalarString($q['category'] ?? null, 'survey');
        $mode = 'new_repository_form';
    }

    if ($questionnaireForm === 'New Questionnaire' && $mode === 'new') {
        $qList = $questionnaireService->getQuestionnaireList(true);
    }

    $questionnaire = null;
    if ($questionnaireJson !== '') {
        $questionnaire = Json::decode($questionnaireJson);
        if (!is_array($questionnaire) || ($questionnaire['resourceType'] ?? null) !== 'Questionnaire') {
            throw new RuntimeException(xlt('The selected repository record does not contain a FHIR Questionnaire.'));
        }
        $copyright = $copyright !== '' ? $copyright : $scalarString($questionnaire['copyright'] ?? null);
    }

    $questionnaireResponse = null;
    if ($questionnaireResponseJson !== '') {
        $questionnaireResponse = Json::decode($questionnaireResponseJson);
        if (!is_array($questionnaireResponse) || ($questionnaireResponse['resourceType'] ?? null) !== 'QuestionnaireResponse') {
            throw new RuntimeException(xlt('The saved response is not a FHIR QuestionnaireResponse.'));
        }
    }

    if ($mode !== 'new' && $questionnaire === null) {
        throw new RuntimeException(xlt('Unable to find FHIR Questionnaire data for this form.'));
    }
} catch (\Throwable $e) {
    ServiceContainer::getLogger()->error(
        'Questionnaire assessment load failed.',
        ['exception' => $e]
    );
    die("<p class='text-danger h5 m-3'>" . xlt('Can not continue') . '</p>');
}

$assessmentTitle = '';
if ($mode !== 'new') {
    $titlePid = $nonNegativeInt($session->get('pid', 0)) ?? 0;
    $titleEncounter = $nonNegativeInt($session->get('encounter', 0)) ?? 0;
    if ($auditForm !== null) {
        $titlePid = $auditForm->pid;
    }
    // Resolve the saved encounter rather than the currently selected encounter.
    if ($auditForm !== null) {
        $titleEncounter = $auditForm->encounter;
    } elseif ($mode === 'update') {
        $formContext = QueryUtils::querySingleRow(
            'SELECT encounter FROM forms WHERE form_id = ? AND formdir = ? AND pid = ? AND deleted = 0 LIMIT 1',
            [$formid, 'questionnaire_assessments', $titlePid]
        );
        $titleEncounter = $nonNegativeInt($formContext['encounter'] ?? null) ?? 0;
    }
    $titlePatient = QueryUtils::querySingleRow('SELECT fname, mname, lname FROM patient_data WHERE pid = ?', [$titlePid]);
    $patientName = trim(implode(' ', array_filter([
        $scalarString($titlePatient['fname'] ?? null),
        $scalarString($titlePatient['mname'] ?? null),
        $scalarString($titlePatient['lname'] ?? null),
    ], static fn (string $part): bool => $part !== '')));
    $titleVisit = QueryUtils::querySingleRow(
        'SELECT date FROM form_encounter WHERE pid = ? AND encounter = ? LIMIT 1',
        [$titlePid, $titleEncounter]
    );
    $encounterDate = $scalarString($titleVisit['date'] ?? null);
    $visitDate = $encounterDate !== '' ? $scalarString(oeFormatShortDate(substr($encounterDate, 0, 10))) : '';
    // Whole sentences so translators can reorder the parts; named tokens (not sprintf) so a
    // translation that drops or renames one shows the token instead of failing the page.
    $titleTemplate = match (true) {
        $patientName !== '' && $visitDate !== '' => xl('{form} for {patient} on {date}'),
        $patientName !== '' => xl('{form} for {patient}'),
        $visitDate !== '' => xl('{form} on {date}'),
        default => '{form}',
    };
    $assessmentTitle = strtr($titleTemplate, ['{form}' => $formName, '{patient}' => $patientName, '{date}' => $visitDate]);
}

$topNote = true;
$bottomNote = false;
$loincText = "<span class='font-weight-bold bg-light text-dark'>" . xlt('Important to Note') . ': </span><i>'
    . xlt('LOINC form definitions are subject to the LOINC')
    . " <a href='http://loinc.org/terms-of-use' target='_blank'> "
    . xlt('terms of use.') . '</a></i>';

switch ($scalarString(OEGlobalsBag::getInstance()->get('questionnaire_display_LOINCnote'), '0')) {
    case '1':
        $topNote = false;
        $bottomNote = true;
        break;
    case '2':
        $topNote = true;
        $bottomNote = true;
        break;
    case '3':
        $topNote = false;
        $bottomNote = false;
        break;
}

if ($isPortal) {
    $theme = stripos($scalarString(OEGlobalsBag::getInstance()->get('portal_css_header')), 'dark') !== false ? 'dark' : 'light';
} else {
    $theme = stripos(OEGlobalsBag::getInstance()->getString('css_header'), 'dark') !== false ? 'dark' : 'light';
}
if ((OEGlobalsBag::getInstance()->get('questionnaire_display_style') ?? 0) == 3) {
    $theme = 'light';
} elseif ((OEGlobalsBag::getInstance()->get('questionnaire_display_style') ?? 0) == 4) {
    $theme = 'dark';
}

if ($isModule || $isDashboard || $isPortal) {
    $container = 'container-fluid';
} elseif (OEGlobalsBag::getInstance()->getBoolean('questionnaire_display_fullscreen')) {
    $container = 'container';
} else {
    $container = 'container-fluid';
}

$questionnaireForJs = json_encode(
    $questionnaire,
    JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
$responseForJs = json_encode(
    $questionnaireResponse,
    JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
// Auditing a portal questionnaire that is in no encounter: staff may file it into one of the
// patient's encounters when they save or chart it (save.php checks the choice).
$encounterChoices = $auditForm !== null && !$auditForm->locked && $auditForm->encounter === 0
    ? (new QuestionnaireEncounterFiling())->latestEncounters($auditForm->pid)
    : [];

$formParams = ['form_id' => $formid];
if ($isPortal) {
    $formParams['isPortal'] = 1;
}
if ($patientPortalOther) {
    $formParams['formOrigin'] = $scalarString($_GET['formOrigin'] ?? null);
}
$formParams['mode'] = $mode;
$formAction = $rootdir . '/forms/questionnaire_assessments/save.php?' . QueryString::build($formParams);
?>
<!DOCTYPE html>
<html>
<head>
    <title id="main_title"><?php echo xlt('Questionnaire'); ?></title>
    <?php Header::setupHeader(['select2', 'bootstrap']); ?>
    <?php require __DIR__ . '/openemr_questionnaire_components.php'; ?>
    <script>
        const questionnaire = <?php echo $questionnaireForJs ?: 'null'; ?>;
        const questionnaireResponse = <?php echo $responseForJs ?: 'null'; ?>;
        const isPortal = <?php echo js_escape((int)$isPortal); ?>;
        const portalOther = <?php echo js_escape((int)$patientPortalOther); ?>;
        let formMode = <?php echo js_escape($mode); ?>;
        let questionnaireRuntime = null;

        function initSelect() {
            const select = $('.select-dropdown');
            select.select2({
                multiple: false,
                placeholder: xl('Type to search.'),
                theme: 'bootstrap4',
                dropdownAutoWidth: true,
                width: 'resolve',
                closeOnSelect: true,
                <?php require($srcdir . '/js/xl/select2.js.php'); ?>
            });
            $(document).on('select2:open', () => {
                document.querySelector('.select2-search__field')?.focus();
            });
            select.on('change', function () {
                top.restoreSession();
                const data = $('#select_item').select2('data');
                if (data?.[0]) {
                    document.getElementById('form_name').value = data[0].text;
                }
                document.qa_form.action = '#';
                document.qa_form.submit();
            });
        }

        function initQuestionnaire() {
            if (!questionnaire) {
                return;
            }
            questionnaireRuntime = OpenEMRQuestionnaire.mount({
                questionnaire,
                questionnaireResponse,
                container: document.getElementById('formContainer'),
                options: {
                    questionLayout: 'vertical',
                },
            });
        }

        function saveQR() {
            if (!isPortal) {
                top.restoreSession();
            }
            if (formMode === 'register' || formMode === 'new') {
                return true;
            }
            if (!questionnaireRuntime) {
                asyncAlertMsg(<?php echo xlj('FHIR Questionnaire runtime is not initialized.'); ?>);
                return false;
            }

            const validation = questionnaireRuntime.validate();
            if (!validation.valid) {
                const message = validation.issues.map((issue) => issue.message).join('<br />');
                dialog.alert(
                    "<span class='h5'>" + xl('Form failed validation!') + '</span><br />' + jsText(message)
                ).then(() => dialog.close());
                return false;
            }

            document.getElementById('questionnaire_response').value = JSON.stringify(
                questionnaireRuntime.getQuestionnaireResponse({ complete: true })
            );
            return true;
        }

        function initPage() {
            if (formMode === 'new') {
                initSelect();
                document.querySelectorAll('.isNew').forEach((element) => element.classList.remove('d-none'));
                return;
            }

            initQuestionnaire();
            document.querySelectorAll('.doCancel').forEach((element) => element.classList.remove('d-none'));
            if (formMode === 'new_repository_form') {
                document.querySelectorAll('.repositoryAction').forEach((element) => element.classList.remove('d-none'));
            }
        }
    </script>
</head>
<body class="bg-light" data-theme="<?php echo attr($theme); ?>">
<div class="<?php echo attr($container); ?>">
    <?php if (!$isPortal && !$isModule && !$isDashboard) { ?>
        <div class="title bg-light text-dark">
            <h4>
                <?php echo $mode === 'new' || $mode === 'new_repository_form'
                    ? xlt('Create Encounter Questionnaires')
                    : xlt('Edit Questionnaire'); ?>
            </h4>
        </div>
    <?php } ?>

    <form
        class="form"
        method="post"
        id="qa_form"
        name="qa_form"
        onsubmit="return saveQR()"
        action="<?php echo attr($formAction); ?>"
    >
        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
        <input type="hidden" id="response_id" name="response_id" value="<?php echo attr($form['response_id'] ?? ''); ?>" />
        <input type="hidden" id="response_meta" name="response_meta" value="<?php echo attr($form['response_meta'] ?? ''); ?>" />
        <input type="hidden" id="copyright" name="copyright" value="<?php echo attr($copyright); ?>" />
        <input type="hidden" id="questionnaire" name="questionnaire" value="<?php echo attr($questionnaireJson); ?>" />
        <input
            type="hidden"
            id="questionnaire_response"
            name="questionnaire_response"
            value="<?php echo attr($questionnaireResponseJson); ?>"
        />

        <?php if ($topNote && !$isPortal) { ?>
            <div>
                <p class="text-center bg-light text-dark"><?php echo $loincText; ?></p>
            </div>
        <?php } ?>

        <div class="mb-3">
            <div class="input-group isNew d-none">
                <label for="category" class="font-weight-bold mt-2 mr-1"><?php echo xlt('Category'); ?>:</label>
                <?php echo generate_select_list('category', 'Observation_Types', $category, '', 'Unassigned', 'form-control-sm'); ?>
            </div>
            <div class="input-group isNew d-none mt-2">
                <label for="select_item" class="font-weight-bold my-2 mr-1">
                    <?php echo xlt('Select new from Questionnaire Repository'); ?>:
                </label>
                <select
                    class="select-dropdown my-2"
                    id="select_item"
                    name="select_item"
                    autocomplete="off"
                    role="combobox"
                    aria-expanded="false"
                >
                    <option value=""></option>
                    <?php foreach ($qList as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $id = $nonNegativeInt($item['id']) ?? 0;
                        if ($id < 1) {
                            continue;
                        }
                        $selected = ((string) $id === $scalarString($repositoryItem)) ? ' selected' : '';
                        echo '<option value="' . attr((string) $id) . '"' . $selected . '>'
                            . text($scalarString($item['name'] ?? null)) . '</option>';
                    } ?>
                </select>
            </div>
            <?php if ($mode === 'new') { ?>
            <div class="input-group isNew">
                <label class="font-weight-bold my-2" for="form_name"><?php echo xlt('Form Name'); ?>:</label>
                <input
                    required
                    type="text"
                    class="form-control skip-template-editor ml-1"
                    id="form_name"
                    name="form_name"
                    title="<?php echo xla('You may edit name to shorten to be more understandable.'); ?>"
                    value="<?php echo attr($formName); ?>"
                />
            </div>
            <?php } else { ?>
                <input type="hidden" id="form_name" name="form_name" value="<?php echo attr($formName); ?>" />
                <h5 class="mt-2"><?php echo text($assessmentTitle); ?></h5>
            <?php } ?>
            <?php if ($encounterChoices !== []) { ?>
                <div class="form-inline mt-2">
                    <label class="font-weight-bold mr-2" for="audit_encounter"><?php echo xlt('Add to encounter'); ?>:</label>
                    <select class="form-control form-control-sm" id="audit_encounter" name="audit_encounter">
                        <option value=""><?php echo xlt('None (assessments only)'); ?></option>
                        <?php foreach ($encounterChoices as $choice) { ?>
                            <option value="<?php echo attr((string) $choice['encounter']); ?>">
                                <?php echo text($choice['date'] . ($choice['reason'] !== '' ? ': ' . $choice['reason'] : '')); ?>
                            </option>
                        <?php } ?>
                    </select>
                    <small class="form-text text-muted ml-2"><?php echo xlt('Filed there when you save or chart this document.'); ?></small>
                </div>
            <?php } ?>
        </div>

        <?php if ($mode !== 'new') { ?>
            <hr />
            <?php if (!$isPortal && !$patientPortalOther) { ?>
                <div class="btn-group my-2">
                    <button type="submit" class="btn btn-primary btn-save"><?php echo xlt('Save Current'); ?></button>
                    <button
                        type="submit"
                        class="btn btn-primary repositoryAction d-none"
                        id="save_registry_top"
                        name="save_registry"
                        onclick="formMode = 'register'"
                    ><?php echo xlt('or Register New'); ?></button>
                    <button
                        type="button"
                        class="btn btn-secondary btn-cancel doCancel d-none"
                        onclick="parent.closeTab(window.name, false)"
                    ><?php echo xlt('Cancel'); ?></button>
                </div>
            <?php } ?>
            <div class="bg-light text-dark" id="formContainer"></div>
            <?php if ($bottomNote && !$isPortal) { ?>
                <div><p class="bg-light text-dark text-center"><?php echo $loincText; ?></p></div>
            <?php } ?>
            <?php if (!$isPortal && !$patientPortalOther) { ?>
                <div class="btn-group my-2">
                    <button type="submit" class="btn btn-primary btn-save"><?php echo xlt('Save Current'); ?></button>
                    <button
                        type="submit"
                        class="btn btn-primary repositoryAction d-none"
                        id="save_registry"
                        name="save_registry"
                        onclick="formMode = 'register'"
                    ><?php echo xlt('or Register New'); ?></button>
                    <button
                        type="button"
                        class="btn btn-secondary btn-cancel doCancel d-none"
                        onclick="parent.closeTab(window.name, false)"
                    ><?php echo xlt('Cancel'); ?></button>
                </div>
            <?php } ?>
        <?php } ?>
    </form>
</div>

<script>
    <?php if ($isPortal || $patientPortalOther) { ?>
    window.addEventListener('message', (event) => {
        // This portal view runs inside an iframe and only expects control messages from its
        // host page, so require the sender to be the parent window in addition to the
        // same-origin check (any same-origin frame could otherwise post here).
        if (event.source !== window.parent || event.origin !== window.location.origin) {
            asyncAlertMsg(<?php echo xlj('Request is not same origin!'); ?>, 15000);
            return;
        }
        if (event.data?.submitForm === true) {
            if (saveQR()) {
                event.preventDefault();
                document.forms[0].submit();
            } else {
                asyncAlertMsg(<?php echo xlj('Form validation failed.'); ?>);
            }
        }
    });
    <?php }
    if ($mode === 'update' && $patientPortalOther && !empty($formid)) { ?>
    parent.postMessage({formid: <?php echo js_escape((string) $formid); ?>}, window.location.origin);
    <?php } ?>

    window.addEventListener('DOMContentLoaded', initPage);
</script>
</body>
</html>
