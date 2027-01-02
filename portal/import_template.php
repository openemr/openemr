<?php

/**
 * import_template.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\DocumentTemplates\DocumentTemplateService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

// Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../vendor/autoload.php");
$globalsBag = OEGlobalsBag::getInstance();
$session = SessionWrapperFactory::getInstance()->getActiveSession();

require_once("../interface/globals.php");
if (!$globalsBag->getBoolean('portal_onsite_two_enable')) {
    echo xlt('Patient Portal is turned off');
    exit;
}

$authUploadTemplates = AclMain::aclCheckCore('admin', 'forms');
if (!$authUploadTemplates) {
    AccessDeniedHelper::deny('Not authorized to access document template management');
}
$templateService = new DocumentTemplateService();
$patient = json_decode($_POST['upload_pid'] ?? '');
$template_content = null;
$terminator = new RequestTerminator();

// Refuse a malformed list or entry. Both callers clear what is saved before they write the list.
$postedList = static function (string $field, callable $isEntry) use ($terminator): array {
    $json = CurrentRequest::get()->request->getString($field);
    try {
        // Json::decode() reads {} as an empty list, so check for a list first.
        $list = is_array(Json::decodeObjects($json)) ? Json::decode($json) : null;
    } catch (\JsonException) {
        $list = null;
    }
    if (!is_array($list) || array_filter($list, $isEntry) !== $list) {
        $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid Request'));
    }
    return $list;
};

if (($_POST['mode'] ?? null) === 'save_profiles') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-profiles', dieOnFail: true);
    $profiles = $postedList('profiles', static fn(mixed $entry): bool => is_array($entry)
        && is_string($entry['id'] ?? null)
        && is_string($entry['profile'] ?? null)
        && is_array($entry['form'] ?? null));
    // A failed save throws. The return value is also false after saving an empty list.
    $templateService->saveAllProfileTemplates($profiles);
    $terminator->respond(new Response(xlt('Profiles successfully saved.')));
}

if (($_REQUEST['mode'] ?? null) === 'render_profile') {
    renderProfileHtml();
    exit;
}

if (($_REQUEST['mode'] ?? null) === 'getPdf') {
    if ($_REQUEST['docid']) {
        $template = $templateService->fetchTemplate($_REQUEST['docid']);
        $dataUrl = 'data:application/pdf;base64,' . base64_encode((string)$template['template_content']);
        echo attr($dataUrl);
        exit();
    }
    $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid File'));
}

if (($_POST['mode'] ?? null) === 'get') {
    if ($_REQUEST['docid']) {
        $template = $templateService->fetchTemplate($_POST['docid']);
        echo $template['template_content'];
        exit();
    }
    $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid File'));
}

if (($_POST['mode'] ?? null) === 'send_profiles') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-send', dieOnFail: true);
    $profiles = $postedList('checked', is_string(...));
    // A failed update throws. The return value is also 0 after unticking every profile.
    // The service deactivates every profile first, so undo that if a later update fails.
    QueryUtils::inTransaction(static fn(): int => $templateService->setProfileActiveStatus($profiles));
    $terminator->respond(new Response(xlt('Profile Templates Successfully set to Active in portal.')));
}

if (($_POST['mode'] ?? null) === 'send') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-send', dieOnFail: true);
    if (!empty($_POST['docid'])) {
        $pids_array = json_decode((string)$_POST['docid']) ?: ['0'];
        // profiles are in an array with flag to indicate a group of template id's
        $ids = json_decode((string)$_POST['checked']) ?: [];
        $master_ids = [];
        foreach ($ids as $id) {
            if (is_array($id)) {
                if ($id[1] !== true) {
                    continue;
                }
                $profile = $id[0];
                // get all template ids for this profile
                $rtn_ids = sqlStatement('SELECT `template_id` as id FROM `document_template_profiles` WHERE `profile` = ? AND `template_id` > "0"', [$profile]);
                while ($rtn_id = sqlFetchArray($rtn_ids)) {
                    $master_ids[$rtn_id['id']] = $profile;
                }
                continue;
            }
            $master_ids[$id] = '';
        }
        if (!is_array($pids_array) || $master_ids === []) {
            $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Error. Problem sending one or more templates.'));
        }
        // A failed send throws. The return value can also be 0 after updating a template already sent.
        $templateService->sendTemplate($pids_array, $master_ids, CurrentRequest::get()->request->getString('category'));
        $terminator->respond(new Response(xlt('Templates Successfully sent to Locations.')));
    }
    $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid Request'));
}

if (($_POST['mode'] ?? null) === 'save') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-save', dieOnFail: true);
    if ($_POST['docid']) {
        if (stripos((string)$_POST['content'], "<?php") === false) {
            $template = $templateService->updateTemplateContent($_POST['docid'], $_POST['content']);
            if ($_POST['service'] === 'window') {
                echo "<script>if (typeof parent.dlgopen === 'undefined') window.close(); else parent.dlgclose();</script>";
            }
        } else {
            $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid Content'));
        }
    } else {
        $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid File'));
    }
} elseif (($_POST['mode'] ?? null) === 'delete') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-delete', dieOnFail: true);
    if ($_POST['docid']) {
        $template = $templateService->deleteTemplate($_POST['docid'], ($_POST['template'] ?? null));
        exit($template);
    }
    $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid File'));
} elseif (($_POST['mode'] ?? null) === 'update_category') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-send', dieOnFail: true);
    if ($_POST['docid']) {
        $template = $templateService->updateTemplateCategory($_POST['docid'], $_POST['category']);
        echo xlt('Template Category successfully changed to new Category') . ' ' . text($_POST['category']);
        exit;
    }
    $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid Request Parameters'));
}

if (isset($_POST['blank-nav-button'])) {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-upload', dieOnFail: true);
    $is_blank = isset($_POST['blank-nav-button']);
    $upload_name = $_POST['upload_name'] ?? '';
    $category = $_POST['template_category'] ?? '';
    $patient = '-1';
    if (!empty($upload_name)) {
        $name = preg_replace("/[^A-Z0-9.]/i", " ", (string)$upload_name);
        try {
            $content = "{ParseAsHTML}";
            $success = $templateService->insertTemplate($patient, $category, $upload_name, $content, 'application/text');
            if (!$success) {
                header('Refresh:3;url= import_template_ui.php');
                echo "<h4 style='color:red;'>" . xlt("New template save failed. Try again.") . "</h4>";
                exit;
            }
        } catch (\Throwable $e) {
            header('Refresh:3;url= import_template_ui.php');
            echo '<h3>' . xlt('Error') . "</h3><h4 style='color:red;'>" .
                text($e->getMessage()) . '</h4>';
            exit;
        }
    }
    header("Location: " . CurrentRequest::get()->server->getString('HTTP_REFERER'));
    die();
}

// templates file import
if ((count($_FILES['template_files']['name'] ?? []) > 0) && !empty($_FILES['template_files']['name'][0] ?? '')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-upload', dieOnFail: true);
    // so it is a template file import. create record(s).
    $import_files = $_FILES["template_files"];
    $total = count($_FILES['template_files']['name']);
    // Check every file before saving any, so a JSON file in the selection refuses it whole
    // rather than leaving the templates before it saved and the ones after it not.
    foreach (CurrentRequest::get()->files->all('template_files') as $upload) {
        if ($upload instanceof UploadedFile && DocumentTemplateService::isJsonFile($upload->getPathname())) {
            header('Refresh:3;url= import_template_ui.php');
            echo '<h3>' . xlt('Error') . "</h3><h4 style='color:red;'>" .
                xlt('JSON files are not templates. Use Import Questionnaires for a FHIR Questionnaire.') . '</h4>';
            exit;
        }
    }
    for ($i = 0; $i < $total; $i++) {
        if ($_FILES['template_files']['error'][$i] !== UPLOAD_ERR_OK) {
            header('Refresh:3;url= import_template_ui.php');
            echo '<h3>' . xlt('Error') . "</h3><h4 style='color:red;'>" .
                xlt('An error occurred: Missing file to upload. Returning to form.') . '</h4>';
            exit;
        }
        // parse out what we need
        $name = preg_replace("/[^A-Z0-9.]/i", " ", (string)$_FILES['template_files']['name'][$i]);
        $parts = pathinfo((string)$name);
        if (in_array(strtolower($parts['extension'] ?? ''), ['php', 'php7', 'php8', 'doc', 'docx'], true)) {
            $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid file type.'));
        }
        $name = ucwords(strtolower($parts["filename"]));
        if (empty($patient)) {
            $patient = ['-1'];
        }
        // get em and dispose
        try {
            $success = $templateService->uploadTemplate($name, $_POST['template_category'], $_FILES['template_files']['tmp_name'][$i], $patient);
            if (!$success) {
                echo "<p>" . xlt("Unable to save files. Use back button!") . "</p>";
                exit;
            }
        } catch (\Throwable $e) {
            header('Refresh:3;url= import_template_ui.php');
            echo '<h3>' . xlt('Error') . "</h3><h4 style='color:red;'>" .
                text($e->getMessage()) . '</h4>';
            exit;
        }
    }
    header("Location: " . CurrentRequest::get()->server->getString('HTTP_REFERER'));
    die();
}

if (isset($_POST['repository-submit']) && !empty($_POST['upload_name'] ?? '')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'import-template-upload', dieOnFail: true);
    $selected_q = (int)($_POST['select_item'] ?? 0);
    $upload_name = $_POST['upload_name'] ?? '';
    $category = $_POST['template_category'] ?? '';
    if (empty($category)) {
        $category = 'questionnaire';
    }
    if (empty($patient) || $patient === [-1]) {
        $patient = '-1';
    }
    if (!empty($upload_name)) {
        // will use same name as questionnaire from repository
        try {
            $content = "{ParseAsHTML}{Questionnaire:$selected_q}" . "\n";
            $mimetype = 'application/text';
            $success = $templateService->insertTemplate($patient, $category, $upload_name, $content, 'application/text');
            if (!$success) {
                header('Refresh:3;url= import_template_ui.php');
                echo "<h4 style='color:red;'>" . xlt("New template save failed. Try again.") . "</h4>";
                exit;
            }
        } catch (\Throwable $e) {
            header('Refresh:3;url= import_template_ui.php');
            echo '<h3>' . xlt('Error') . "</h3><h4 style='color:red;'>" .
                text($e->getMessage()) . '</h4>';
            exit;
        }
    }
    header("Location: " . CurrentRequest::get()->server->getString('HTTP_REFERER'));
    die();
}

if (($_REQUEST['mode'] ?? '') === 'editor_render_html') {
    if ($_REQUEST['docid']) {
        $content = $templateService->fetchTemplate($_REQUEST['docid']);
        $template_content = $content['template_content'];
        if ($content['mime'] === 'application/pdf') {
            $content = "<iframe width='100%' height='100%' src='data:application/pdf;base64, " .
                attr(base64_encode((string)$template_content)) . "'></iframe>";
            echo $content;
            exit;
        }
        renderEditorHtml($_REQUEST['docid'], $template_content);
    } else {
        $terminator->error(Response::HTTP_BAD_REQUEST, xlt('Invalid File'));
    }
}

function renderEditorHtml($template_id, $content): void
{
    global $authUploadTemplates;
    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    // Purify on render as well as on write — Summernote loads the textarea
    // value as HTML, and older rows may pre-date write-time purification.
    // Look up the stored mime so PDF and other binary templates skip HTML sanitization.
    $existing = QueryUtils::querySingleRow('SELECT `mime` FROM `document_templates` WHERE `id` = ?', [$template_id]);
    $mimetype = is_array($existing) && is_string($existing['mime'] ?? null) ? $existing['mime'] : null;
    $content = DocumentTemplateService::purifyTemplateContent((string) $content, $mimetype);

    $lists = [
        '{ParseAsHTML}', '{ParseAsText}', '{styleBlockStart}', '{styleBlockEnd}', '{SignaturesRequired}', '{TextInput}', '{sizedTextInput:120px}', '{smTextInput}', '{TextBox:03x080}', '{CheckMark}', '{RadioGroup:option1_many...}', '{RadioGroupInline:option1_many...}', '{ynRadioGroup}', '{TrueFalseRadioGroup}', '{DatePicker}', '{DateTimePicker}', '{StandardDatePicker}', '{CurrentDate:"global"}', '{CurrentTime}', '{DOS}', '{ReferringDOC}', '{ProviderName}', '{ProviderSpecialty}', '{PatientID}', '{PatientName}', '{PatientSex}', '{PatientDOB}', '{PatientAge}', '{PatientWeight}', '{PatientHeight}', '{PatientBMI}', '{PatientPhone}', '{Address}', '{City}', '{State}', '{Zip}', '{PatientSignature}', '{AdminSignature}', '{WitnessSignature}', '{AcknowledgePdf:pdf name or id:title}', '{EncounterForm:LBF}', '{Questionnaire:name or id}', '{Medications}', '{ProblemList}', '{Allergies}', '{ChiefComplaint}', '{DEM: }', '{HIS: }', '{LBF: }', '{GRP}{/GRP}'
    ];
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <?php Header::setupHeader(['summernote']); ?>
    </head>
    <style>
      input:focus,
      input:active {
        outline: 0 !important;
        -webkit-appearance: none;
        box-shadow: none !important;
      }

      .list-group-item {
        font-size: .9rem;
      }

      .note-editable {
        height: 78vh !important;
      }
    </style>
    <body>
        <div class="container-fluid">
            <div class="row">
                <div class="col-10 px-1 sticky-top">
                    <form class="sticky-top" action='./import_template.php' method='post'>
                        <input type="hidden" name="csrf_token_form" id="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken($session, 'import-template-save'); ?>" />
                        <input type="hidden" name="docid" value="<?php echo attr($template_id) ?>">
                        <input type='hidden' name='mode' value="save">
                        <input type='hidden' name='service' value='window'>
                        <textarea cols='80' rows='10' id='templateContent' name='content'><?php echo text($content) ?></textarea>
                        <div class="row btn-group mt-1 float-right">
                            <div class='col btn-group mt-1 float-right'>
                                <?php if ($authUploadTemplates) { ?>
                                    <button type="submit" class="btn btn-sm btn-primary"><?php echo xlt("Save"); ?></button>
                                <?php } else { ?>
                                    <button disabled title="<?php echo xla("Not Authorized to Edit Templates") ?>" type="submit" class="btn btn-sm btn-primary"><?php echo xlt("Save"); ?></button>
                                <?php } ?>
                                <button type='button' class='btn btn-sm btn-secondary' onclick='parent.window.close() || parent.dlgclose()'><?php echo xlt('Cancel'); ?></button>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="col-sm-2 px-0">
                    <div class='h4'><?php echo xlt("Directives") ?></div>
                    <ul class='list-group list-group-flush pl-1 mb-5'>
                        <?php
                        foreach ($lists as $list) {
                            // list item is both clickable and draggable
                            echo '<li class="list-group-item p-1 directive-item"'
                                . ' draggable="true"'
                                . ' data-directive="' . attr($list) . '">'
                                . text($list)
                                . '</li>';
                        }
                        ?>
                    </ul>
                </div>

            </div>
        </div>
    </body>
    <script>
        let isDialog = false;
        let height = 550;
        let max = 680;
        <?php if (!empty($_REQUEST['dialog'] ?? '')) { ?>
        isDialog = true;
        height = 425;
        max = 600;
        <?php } ?>
        let editor = '';
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('.list-group-item').forEach(item => {
                item.addEventListener('mouseup', event => {
                    let input = event.currentTarget;
                    input.focus();
                    input.select();
                })
            })
        });
        $(function () {
            $('#templateContent').summernote({
                placeholder: 'Start typing here...',
                height: 550,
                minHeight: 300,
                maxHeight: 800,
                width: '100%',
                tabsize: 4,
                focus: true,
                disableDragAndDrop: true,
                dialogsInBody: true,
                dialogsFade: true
            });
        });
    </script>
    <script>
        // … your existing JS (dialogs, Summernote init, etc.) …

        function initDirectiveHelpers() {
            var $template = $('#templateContent');

            if (!$template.length) {
                return;
            }

            /**
             * Insert a directive string at the current caret position.
             * Uses Summernote if active, else falls back to plain textarea insertion.
             */
            function insertDirective(text) {
                if (!text) {
                    return;
                }

                // Summernote active: use its editor API
                if ($template.next('.note-editor').length && $template.data('summernote')) {
                    $template.summernote('focus');
                    $template.summernote('editor.insertText', text);
                    return;
                }

                // Fallback: plain textarea
                var el = $template.get(0);
                if (!el) {
                    return;
                }

                var start = el.selectionStart || 0;
                var end = el.selectionEnd || 0;
                var value = el.value || '';

                el.value = value.substring(0, start) + text + value.substring(end);
                var caret = start + text.length;
                el.selectionStart = el.selectionEnd = caret;
                el.focus();
            }

            // CLICK: insert on click for accessibility / speed
            $(document).on('click', '.directive-item', function (e) {
                e.preventDefault();
                var text = $(this).data('directive') || '';
                insertDirective(text);
            });

            // DRAG: start dragging directive text
            $(document).on('dragstart', '.directive-item', function (e) {
                var text = $(this).data('directive') || '';
                if (!text) {
                    return;
                }

                var dt = e.originalEvent.dataTransfer;
                dt.setData('text/plain', text);
                dt.effectAllowed = 'copy';
            });

            // Fallback: drop directly on the underlying textarea (if visible)
            $template.on('dragover', function (e) {
                e.preventDefault();
            }).on('drop', function (e) {
                e.preventDefault();
                var dt = e.originalEvent.dataTransfer;
                var text = dt.getData('text/plain');
                insertDirective(text);
            });

            // Summernote editor surface: accept drops on the content area
            $template.on('summernote.init', function () {
                var $editable = $(this).next('.note-editor').find('.note-editable');

                $editable.on('dragover', function (e) {
                    e.preventDefault();
                }).on('drop', function (e) {
                    e.preventDefault();
                    var dt = e.originalEvent.dataTransfer;
                    var text = dt.getData('text/plain');
                    insertDirective(text);
                });
            });
        }

        $(function () {
            // Ensure this runs after Summernote init code
            initDirectiveHelpers();
        });
    </script>

    </html>
<?php }

/**
 *
 */
function renderProfileHtml(): void
{
    global $templateService, $globalsBag;
    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    $category_list = $templateService->fetchDefaultCategories();
    $profile_list = $templateService->fetchDefaultProfiles();
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <?php
        if (empty($globalsBag->get('openemr_version'))) {
            Header::setupHeader(['opener', 'sortablejs']);
        } else {
            Header::setupHeader(['opener']); ?>
            <script src="<?php echo attr(OEGlobalsBag::getInstance()->getString('web_root') . '/portal/public/assets/sortablejs/Sortable.min.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
        <?php } ?>
    </head>
    <style>
      body {
        overflow: hidden;
      }

      .list-group-item {
        cursor: move;
      }

      strong {
        font-weight: 600;
      }

      .col-height {
        max-height: 95vh;
        overflow-y: auto;
        overflow-x: hidden;
      }

      .note-editor.dragover .note-dropzone {
        display: none
      }
    </style>
    <script>
        const profiles = <?php echo js_escape($profile_list); ?>;
        document.addEventListener('DOMContentLoaded', function () {
            // init drag and drop
            let repository = document.getElementById('drag_repository');
            Sortable.create(repository, {
                group: {
                    name: 'repo',
                    handle: '.move-handle',
                    pull: 'clone'
                },
                sort: true,
                animation: 150,
                onAdd: function (evt) {
                    let el = evt.item;
                    el.parentNode.removeChild(el);
                }
            });

            Object.keys(profiles).forEach(key => {
                let profileEl = profiles[key]['option_id']
                let id = document.getElementById(profileEl);
                Sortable.create(id, {
                    group: {
                        name: 'repo',
                        delay: 1000,
                        handle: '.move-handle',
                        put: (to, from, dragEl, event) => {
                            for (let i = 0; i < to.el.children.length; i++) {
                                if (to.el.children[i].getAttribute('data-id') === dragEl.getAttribute('data-id')) {
                                    return false
                                }
                            }
                            return true
                        },
                    },
                    onAdd: function (evt) {
                        let el = evt.item;
                        el.getElementsByTagName('form')[0].classList.remove("d-none");
                    },
                    animation: 150
                });
            });
        });
        top.restoreSession();

        // Save every profile's template list and options, then reload the opener.
        async function submitProfiles() {
            top.restoreSession();
            let target = document.getElementById('edit-profiles');
            let profileTarget = target.querySelectorAll('ul');
            let formTarget = target.querySelectorAll('form');
            let profileArray = [];
            let listData = {};
            profileTarget.forEach((ulItem, index) => {
                let lists = ulItem.querySelectorAll('li');
                lists.forEach((item, index) => {
                    //console.log({index, item})
                    let pform = item.getElementsByTagName('form')[0];
                    let formData = $(pform).serializeArray();
                    listData = {
                        'form': formData,
                        'profile': ulItem.dataset.profile,
                        'id': item.dataset.id,
                        'category': item.dataset.category,
                        'name': item.dataset.name
                    }
                    profileArray.push(listData);
                });
            });
            const data = new FormData();
            data.append('profiles', JSON.stringify(profileArray));
            data.append('mode', 'save_profiles');
            data.append('csrf_token_form', <?php echo js_escape(CsrfUtils::collectCsrfToken($session, 'import-template-profiles')); ?>);
            const errorMessage = xl('The request failed. Please try again.');
            const saved = await import(<?php echo js_escape(OEGlobalsBag::getInstance()->getWebRoot() . '/public/js/portal/template-request.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>).then(
                ({ sendTemplateRequest }) => sendTemplateRequest('./import_template.php', data, { showAlert: asyncAlertMsg, duration: 1000, errorMessage }),
                () => asyncAlertMsg(errorMessage, 5000, 'danger', 'lg').then(() => false)
            );
            if (saved) {
                opener.document.edit_form.submit();
                dlgclose();
            }
        }
    </script>
    <body>
        <div class='container-fluid'>
            <?php
            // exclude templates sent to all patients(defaults)
            $templates = $templateService->getTemplateListAllCategories(-1, true);
            ?>
            <div class='row'>
                <div class='col-6 col-height'>
                    <nav id='disposeProfile' class='navbar navbar-light bg-light sticky-top'>
                        <div class='btn-group'>
                            <button class='btn btn-primary btn-save btn-sm' onclick='return submitProfiles();'><?php echo xlt('Save Profiles'); ?></button>
                            <button class='btn btn-secondary btn-cancel btn-sm' onclick='dlgclose();'><?php echo xlt('Quit'); ?></button>
                        </div>
                    </nav>
                    <div class="border-left border-right">
                        <div class='bg-dark text-light py-1 mb-2 text-center'><?php echo xlt('Available Templates'); ?></div>
                        <ul id='drag_repository' class='list-group mx-2 mb-2'>
                            <?php
                            foreach ($templates as $cat => $files) {
                                if (empty($cat)) {
                                    $cat = xlt('General');
                                }
                                foreach ($files as $file) {
                                    $template_id = attr($file['id']);
                                    $title = $category_list[$cat]['title'] ?: $cat;
                                    $title_esc = attr($title);
                                    $this_name = attr($file['template_name']);
                                    if ($file['mime'] === 'application/pdf') {
                                        continue;
                                    }
                                    /* The drag container */
                                    echo "<li class='list-group-item px-1 py-1 mb-1 bg-primary' data-id='$template_id' data-name='$this_name' data-category='$title_esc'>" .
                                        "<strong>" . text($file['template_name']) .
                                        '</strong>' . ' ' . xlt('in category') . ' ' .
                                        '<strong>' . text($title) . '</strong>';
                                    ?>
                                    <form class='form form-inline bg-light text-dark py-1 pl-1 d-none'>
                                        <div class='input-group-sm input-group-prepend'>
                                            <label class="form-check-inline d-none"><?php echo xlt('OneTime') ?>
                                                <input name="onetimeIsOkay" type='checkbox' class="input-control-sm ml-1 mt-1" title="<?php echo xla('Enable Auto Portal log in for presenting document to patient.') ?>" />
                                            </label>
                                        </div>
                                        <label class='font-weight-bold mr-1 d-none'><?php echo xlt('Notify') ?></label>
                                        <div class='input-group-sm input-group-prepend d-none'>
                                            <input name="notify_days" type="text" style="width: 50px;" class='input-control-sm ml-1' placeholder="<?php echo xla('days') ?>" value="" />
                                            <label class="mx-1"><?php echo xlt('Days') ?></label>
                                        </div>
                                        <div class='input-group-sm input-group-prepend'>
                                            <select name="notify_when" class='input-control-sm mx-1 d-none'>
                                                <option value=""><?php echo xlt('Unassigned'); ?></option>
                                                <option value="new"><?php echo xlt('New'); ?></option>
                                                <option value='before_appointment'><?php echo xlt('Before Appointment'); ?></option>
                                                <option value='after_appointment'><?php echo xlt('After Appointment'); ?></option>
                                                <option value="before_expires"><?php echo xlt('Before Expires'); ?></option>
                                                <option value="in_edit"><?php echo xlt('In Edit'); ?></option>
                                            </select>
                                        </div>
                                        <div class='input-group-sm input-group-prepend'>
                                            <label class="form-check-inline"><?php echo xlt('Recurring') ?>
                                                <input name="recurring" type='checkbox' class="input-control-sm ml-1 mt-1" />
                                            </label>
                                        </div>
                                        <div class='input-group-sm input-group-prepend'>
                                            <label><?php echo xlt('On') ?></label>
                                            <select name="when" class='input-control-sm mx-1'>
                                                <!--<option value=""><?php /* echo xlt('Unassigned') */ ?></option>-->
                                                <option value="completed"><?php echo xlt('Completed') ?></option>
                                                <option value='always'><?php echo xlt('Always') ?></option>
                                                <option value='once'><?php echo xlt('One time') ?></option>
                                            </select>
                                        </div>
                                        <div class='input-group-sm input-group-prepend'>
                                            <label><?php echo xlt('Every') ?></label>
                                            <input name="days" type="text" style="width: 50px;" class='input-control-sm ml-1' placeholder="<?php echo xla('days') ?>" value="" />
                                            <label class="mx-1"><?php echo xlt('Days') ?></label>
                                        </div>
                                    </form>
                                    <?php
                                    echo '</li>' . "\n";
                                }
                            }
                            ?>
                        </ul>
                    </div>
                </div>
                <div class='col-6 col-height'>
                    <div id="edit-profiles" class='control-group mx-1 border-left border-right'>
                        <?php
                        foreach ($profile_list as $profile => $profiles) {
                            $profile_items_list = $templateService->getTemplateListByProfile($profile);
                            $profile_esc = attr($profile);
                            ?>
                            <div class='bg-dark text-light mb-1 py-1 pl-1'><?php echo xlt($profiles['title']) ?></div>
                            <?php
                            echo "<ul id='$profile_esc' class='list-group mx-2 mb-2' data-profile='$profile_esc'>\n";
                            foreach ($profile_items_list as $cat => $files) {
                                if (empty($cat)) {
                                    $cat = xlt('General');
                                }
                                foreach ($files as $file) {
                                    $template_id = attr($file['id']);
                                    $this_cat = attr($file['category']);
                                    $title = $category_list[$file['category']]['title'] ?: $cat;
                                    $this_name = attr($file['template_name']);
                                    $events = $templateService->fetchTemplateEvent($profile, $template_id);
                                    $recurring = attr($events['recurring'] ?? '');
                                    $trigger = attr($events['event_trigger'] ?? ''); // max 32 char
                                    $notify_trigger = attr($events['notify_trigger'] ?? ''); // max 32 char
                                    $days = attr($events['period'] ?? '');
                                    $notify_days = attr($events['notify_period'] ?? '');
                                    if ($file['mime'] === 'application/pdf') {
                                        continue;
                                    }
                                    ?>
                                    <li class='list-group-item bg-warning text-light px-1 py-1 mb-1' data-id="<?php echo $template_id; ?>" data-name="<?php echo $this_name; ?>" data-category="<?php echo $this_cat; ?>">
                                        <span class="p-1 font-weight-bold"><?php echo text($file['template_name']) . ' ' . xlt('in category') . ' ' . text($title); ?></span>
                                        <!-- Notice! The notify event input is patched out until I get around to it. -->
                                        <form class='form form-inline bg-light text-dark py-1 pl-1'>
                                            <div class='input-group-sm input-group-prepend d-none'>
                                                <label class="form-check-inline"><?php echo xlt('OneTime') ?>
                                                    <input name="onetimeIsOkay" type='checkbox' class="input-control-sm ml-1 mt-1" title="<?php echo xla('Enable Auto Portal log in for presenting document to patient.') ?>" />
                                                </label>
                                            </div>
                                            <label class='font-weight-bold mr-1 d-none'><?php echo xlt('Notify') ?></label>
                                            <div class='input-group-sm input-group-prepend d-none'>
                                                <input name="notify_days" type="text" style="width: 50px;" class='input-control-sm ml-1' placeholder="<?php echo xla('days') ?>" value="<?php echo $notify_days ?>" />
                                                <label class="mx-1"><?php echo xlt('Days') ?></label>
                                            </div>
                                            <div class='input-group-sm input-group-prepend d-none'>
                                                <select name="notify_when" class='input-control-sm mx-1'>
                                                    <option value=""><?php echo xlt('Unassigned'); ?></option>
                                                    <option <?php echo $notify_trigger === 'new' ? 'selected' : ''; ?> value="new"><?php echo xlt('New'); ?></option>
                                                    <option <?php echo $notify_trigger === 'before_appointment' ? 'selected' : ''; ?> value='before_appointment'><?php echo xlt('Before Appointment'); ?></option>
                                                    <option <?php echo $notify_trigger === 'after_appointment' ? 'selected' : ''; ?> value='after_appointment'><?php echo xlt('After Appointment'); ?></option>
                                                    <option <?php echo $notify_trigger === 'before_expires' ? 'selected' : ''; ?> value="before_expires"><?php echo xlt('Before Expires'); ?></option>
                                                    <option <?php echo $notify_trigger === 'in_edit' ? 'selected' : ''; ?> value="in_edit"><?php echo xlt('In Edit'); ?></option>
                                                </select>
                                            </div>
                                            <div class='input-group-sm input-group-prepend'>
                                                <label class="form-check-inline"><?php echo xlt('Recurring') ?>
                                                    <input <?php echo $recurring ? 'checked' : '' ?> name="recurring" type='checkbox' class="input-control-sm ml-1 mt-1" />
                                                </label>
                                            </div>
                                            <div class='input-group-sm input-group-prepend'>
                                                <label><?php echo xlt('On') ?></label>
                                                <select name="when" class='input-control-sm mx-1'>
                                                    <!--<option value=""><?php /* echo xlt('Unassigned') */ ?></option>-->
                                                    <option <?php echo $trigger === 'completed' ? 'selected' : ''; ?> value="completed"><?php echo xlt('Completed') ?></option>
                                                    <option <?php echo $trigger === 'always' ? 'selected' : ''; ?> value='always'><?php echo xlt('Always') ?></option>
                                                    <option <?php echo $trigger === 'once' ? 'selected' : ''; ?> value='once'><?php echo xlt('One time') ?></option>
                                                    <option <?php echo $trigger === '30:90:365' ? 'selected' : ''; ?> value='30:90:365'><?php echo xlt('30-90-365') ?></option>
                                                </select>
                                            </div>
                                            <div class='input-group-sm input-group-prepend'>
                                                <label><?php echo xlt('Every') ?></label>
                                                <input name="days" type="text" style="width: 50px;" class='input-control-sm ml-1' placeholder="<?php echo xla('days') ?>" value="<?php echo $days ?>" />
                                                <label class="mx-1" for="<?php echo $profile_esc ?>-days"><?php echo xlt('Days') ?></label>
                                            </div>
                                        </form>
                                    </li>
                                    <?php
                                }
                            }
                            echo "</ul>\n";
                        }
                        ?>
                    </div>
                </div>
            </div>
        </div>
        <hr />
    </body>
    </html>
<?php }
