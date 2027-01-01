<?php

/**
 * Validate uploaded translations and display the CSV import preview.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Kevin Yeh <kevin.y@integralemr.com>
 * @author  Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2014 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2021 Rod Roark <rod@sunsetsystems.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;

// Ensure this script is not called separately
if (!isset($langModuleFlag) || $langModuleFlag !== true) {
    die(function_exists('xlt') ? xlt('Authentication Error') : 'Authentication Error');
}

// gacl control
$thisauth = AclMain::aclCheckCore('admin', 'language');
if (!$thisauth) {
    echo "<html>\n<body>\n";
    echo "<p>" . xlt('You are not authorized for this.') . "</p>\n";
    echo "</body>\n</html>\n";
    exit();
}

require_once("translation_utilities.php");

if (!isset($_FILES['language_file'])) {
    die(xlt('No file specified'));
}

$lang_id = CurrentRequest::get()->request->getString('language_id');
if ($lang_id === '') {
    die(xlt('No Language ID specified'));
}

$resLanguage = sqlStatement("select * from lang_languages where  lang_id = ?", [$lang_id]);
$rowLanguage = sqlFetchArray($resLanguage);
$lang_description = $rowLanguage['lang_description'];

$handle = utf8_fopen_read($_FILES["language_file"]["tmp_name"]);
$file_contents = [];
if ($handle) {
    while (($data = fgetcsv($handle, null, ",", '"', "\\")) !== false) {
        $file_contents[] = $data;
    }
}

$rowsJson = null;
try {
    $rowsJson = Json::encode($file_contents);
} catch (\JsonException $e) {
    ServiceContainer::getLogger()->warning('Could not encode the uploaded language CSV', ['exception' => $e]);
}
if (count($file_contents) === 0 || $rowsJson === null) {
    die(xlt('Unable to Parse file! Verify File encoding'));
}

?>

<div id="status"></div>
<div id="information"></div>
<div id="file-display"
     data-bind="template: { name: 'file-info' }"
     data-rows="<?php echo attr($rowsJson); ?>"
     data-language-id="<?php echo attr($lang_id); ?>"
     data-csrf-token="<?php echo attr(CsrfUtils::collectCsrfToken(session: SessionWrapperFactory::getInstance()->getActiveSession())); ?>"
     data-preview-status="<?php echo xla('Generating preview data. Please Wait'); ?>"
     data-commit-status="<?php echo xla('Committing changes. Please Wait'); ?>"
     data-request-error="<?php echo xla('Unable to confirm the changes. Preview the translations again before committing.'); ?>">
</div>

<script type="text/html" id="file-info">

    <!-- ko if: error -->
    <div role="alert" class="alert alert-danger" data-bind="text: error"></div>
    <!-- /ko -->
    <div id="verify" data-bind="visible: mode()=='verify' ">
        <h1>
            <?php echo xlt('Verify Contents to apply to') . ' ' . text($lang_description); ?>
        </h1>
        <span><?php echo xlt('Choose constant column'); ?></span> <select data-bind="options: header,optionsText: 'text', value: constant_choice" ></select><br>

        <span><?php echo xlt('Choose definition column'); ?></span> <select data-bind="options: header,optionsText: 'text', value: definition_choice" ></select><br>

        <input type="button" id="preview" value="<?php echo xla('Preview Changes'); ?>" data-bind="click: previewChanges"></input>

        <table>
            <thead>
                <tr data-bind="foreach: header">
                        <th data-bind="text:$data.text, attr: { index: $index}"></th>
                </tr>
            </thead>
            <tbody>
                <?php
                for ($idx = 1; $idx < count($file_contents); $idx++) {
                    $row = $file_contents[$idx];
                    echo "<tr>";
                    foreach ($row as $cell) {
                        echo "<td>" . text($cell) . "</td>";
                    }
                    echo "</tr>";
                }
                ?>
            </tbody>
        </table>
    </div>

    <!-- ko if: mode()=='preview' -->
    <div id="preview" data-bind="with: result">
        <h1><?php echo xlt('Preview Changes'); ?></h1>
        <input type="button" id="preview" value="<?php echo xla('Commit Changes'); ?>" data-bind="click: $root.commitChanges"></input>
        <div>
            <span><?php echo xlt('Unchanged Entries verified'); ?>:</span><span data-bind="text:unchanged"></span>
        </div>
        <div>
            <span><?php echo xlt('Empty Definitions'); ?>:</span><span data-bind="text:empty"></span>
        </div>
        <div>
            <div><?php echo xlt('Created Definitions'); ?>:</span><span data-bind="text:created.length"></div>
            <div><?php echo xlt('Updated Definitions'); ?>:</span><span data-bind="text:updated.length"></div>
            <h3><?php echo xlt('Created Definitions List'); ?></h3>
            <div data-bind="foreach: created">
                <div data-bind="text:$data"></div>
            </div>
            <h3><?php echo xlt('Updated Definitions List'); ?></h3>
            <div data-bind="foreach: updated">
                <div data-bind="text:$data"></div>
            </div>
        </div>
    </div>
    <!-- /ko -->

    <!-- ko if: mode()=='committed' -->
    <div id="committed" data-bind="with: result">
        <h1><?php echo xlt('Committed Changes'); ?></h1>
        <div>
            <span><?php echo xlt('Unchanged Entries verified'); ?>:</span><span data-bind="text:unchanged"></span>
        </div>
        <div>
            <span><?php echo xlt('Empty Definitions'); ?>:</span><span data-bind="text:empty"></span>
        </div>
        <div>
            <div><?php echo xlt('Created Definitions'); ?>:</span><span data-bind="text:created.length"></div>
            <div><?php echo xlt('Updated Definitions'); ?>:</span><span data-bind="text:updated.length"></div>
            <h3><?php echo xlt('Created Definitions List'); ?></h3>
            <div data-bind="foreach: created">
                <div data-bind="text:$data"></div>
            </div>
            <h3><?php echo xlt('Updated Definitions List'); ?></h3>
            <div data-bind="foreach: updated">
                <div data-bind="text:$data"></div>
            </div>
        </div>
    </div>
    <!-- /ko -->

    <!-- ko if: mode() === 'processing' -->
        <span data-bind="text:processingStatus"></span><i class="fa fa-spinner fa-spin"></i>
    <!-- /ko -->
</script>

<script type="module" src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot()); ?>/public/js/language-csv-import.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>

<?php echo activate_lang_tab('csv-link'); ?>
