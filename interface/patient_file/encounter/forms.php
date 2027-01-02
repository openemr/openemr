<?php

/**
 * forms.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2021 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();

/**
 * @var string $srcdir
 * @var string $rootdir
 * @var string $attendant_type
 * @var int $pid
 * @var int $encounter
 * @var int $userauthorized
 * @var int $therapy_group
 */

require_once($srcdir . "/group.inc.php");
require_once($srcdir . '/ESign/Api.php');
require_once($srcdir . "/../controllers/C_Document.class.php");

use ESign\Api;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\FormLocator;
use OpenEMR\Common\Forms\FormReportRenderer;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;
use OpenEMR\Events\Encounter\EncounterMenuEvent;
use OpenEMR\Forms\LockedEncounterBillingForms;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\FormService;
use OpenEMR\Services\Questionnaire\AvailabilityContext;
use OpenEMR\Services\Questionnaire\QuestionnaireAvailabilityService;
use OpenEMR\Services\Questionnaire\QuestionnaireSurface;
use OpenEMR\Services\UserService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);

$expand_default = (int)OEGlobalsBag::getInstance()->getBoolean('expand_form') ? 'show' : 'hide';
$reviewMode = false;
if (!empty($_REQUEST['review_id'])) {
    $reviewMode = true;
    $encounter = sanitizeNumber($_REQUEST['review_id']);
}

$is_group = $attendant_type == 'gid';
$groupId = ($attendant_type == 'gid') ? $therapy_group : null;
$attendant_id = $attendant_type == 'pid' ? $pid : $therapy_group;
if ($is_group && !AclMain::aclCheckCore("groups", "glog", false, ['view', 'write'])) {
    echo xlt("access not allowed");
    exit();
}

$eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
// instantiate the locator at the beginning so our file caching can be reused.
$formLocator = new FormLocator();
// The AMC checkboxes save through library/ajax/amc_misc_data.php, which takes the same permission.
$canRecordAmc = AclMain::aclCheckCore('patients', 'med', '', ['write', 'addonly'])
    || AclMain::aclCheckCore('encounters', 'notes', '', ['write', 'addonly']);
?>
<!DOCTYPE html>
<html>
<head>

<title class="title"></title>
<?php require $srcdir . '/js/xl/dygraphs.js.php'; ?>

<?php Header::setupHeader(['common', 'esign', 'dygraphs', 'utility']); ?>

<?php
$esignApi = new Api();
?>

<?php // if the track_anything form exists, then include the styling and js functions (and js variable) for graphing
if (file_exists(__DIR__ . "/../../forms/track_anything/style.css")) { ?>
    <script>
        var csrf_token_js = <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>;
    </script>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/track_anything/report.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
    <link rel="stylesheet" href="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/track_anything/style.css?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>">
<?php } ?>

<?php
// If the user requested attachment of any orphaned procedure orders, do it.
if (!empty($_GET['attachid'])) {
    $attachid = explode(',', (string) $_GET['attachid']);
    foreach ($attachid as $aid) {
        $aid = intval($aid);
        if (!$aid) {
            continue;
        }
        $tmp = sqlQuery(
            "SELECT COUNT(*) AS count FROM procedure_order WHERE " .
            "procedure_order_id = ? AND patient_id = ? AND encounter_id = 0 AND activity = 1",
            [$aid, $pid]
        );
        if (!empty($tmp['count'])) {
            sqlStatement(
                "UPDATE procedure_order SET encounter_id = ? WHERE " .
                "procedure_order_id = ? AND patient_id = ? AND encounter_id = 0 AND activity = 1",
                [$encounter, $aid, $pid]
            );
            (new FormService())->addForm($encounter, "Procedure Order", $aid, "procedure_order", $pid, $userauthorized);
        }
    }
}
?>


<?php
// If google sign-in enable then add scripts.
if (OEGlobalsBag::getInstance()->getBoolean('google_signin_enabled') && !empty(OEGlobalsBag::getInstance()->getString('google_signin_client_id'))) { ?>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/library/js/gSignIn.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
<?php } ?>

<script>
    $(function () {
        var formConfig = <?php echo $esignApi->formConfigToJson(); ?>;
        $(".esign-button-form").esign(
            formConfig,
            {
                afterFormSuccess: function (response) {
                    if (response.locked) {
                        var editButtonId = "form-edit-button-" + response.formDir + "-" + response.formId;
                        $("#" + editButtonId).replaceWith(response.editButtonHtml);
                    }

                    var logId = "esign-signature-log-" + response.formDir + "-" + response.formId;
                    $.post(formConfig.logViewAction, response, function (html) {
                        $("#" + logId).replaceWith(html);
                    });
                }
            }
        );

        var encounterConfig = <?php echo $esignApi->encounterConfigToJson(); ?>;
        $(".esign-button-encounter").esign(
            encounterConfig,
            {
                afterFormSuccess: function (response) {
                    if (response.locked) {
                        // due to the way that a locked encounter can trigger parts of the UX to be disabled / hidden
                        // (like updating log contents, navigation, and edit buttons on the forms), we want to ensure
                        // that after an encounter is signed, the page is reloaded to reflect those changes.
                        window.location.reload();
                    } else {
                        // if there was an error applying the signature, we don't want to reload the page, but we do want to update the log in case there is information there about the error
                        var logId = "esign-signature-log-encounter-" + response.encounterId;
                        $.post(encounterConfig.logViewAction, response, function (html) {
                            $("#" + logId).replaceWith(html);
                        });
                    }
                }
            }
        );

        if ($('#amc-read-only').length) { $('#prov_edu_res, #provide_sum_pat_flag, #trans_trand_care, #med_reconc_perf, #soc_provided').prop('disabled', true); } $("#prov_edu_res").click(function () {
            if ($('#prov_edu_res').prop('checked')) {
                var mode = "add";
            } else {
                var mode = "remove";
            }
            var box = $('#prov_edu_res').prop('disabled', true); top.restoreSession();
            $.post("../../../library/ajax/amc_misc_data.php",
                {
                    amc_id: "patient_edu_amc",
                    complete: true,
                    mode: mode,
                    patient_id: <?php echo js_escape($pid); ?>,
                    object_category: "form_encounter",
                    object_id: <?php echo js_escape($encounter); ?>,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                }
            ).fail(function () { box.prop('checked', mode !== 'add'); alert(xl('Unable to save the change.')); }).always(function () { box.prop('disabled', false); });
        });

        $("#provide_sum_pat_flag").click(function () {
            if ($('#provide_sum_pat_flag').prop('checked')) {
                var mode = "add";
            } else {
                var mode = "remove";
            }
            var box = $('#provide_sum_pat_flag').prop('disabled', true); top.restoreSession();
            $.post("../../../library/ajax/amc_misc_data.php",
                {
                    amc_id: "provide_sum_pat_amc",
                    complete: true,
                    mode: mode,
                    patient_id: <?php echo js_escape($pid); ?>,
                    object_category: "form_encounter",
                    object_id: <?php echo js_escape($encounter); ?>,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                }
            ).fail(function () { box.prop('checked', mode !== 'add'); alert(xl('Unable to save the change.')); }).always(function () { box.prop('disabled', false); });
        });

        function lockAmcTrio() { $('#trans_trand_care, #med_reconc_perf, #soc_provided').prop('disabled', true); } function unlockAmcTrio() { $('#trans_trand_care').prop('disabled', false); $('#med_reconc_perf, #soc_provided').prop('disabled', !$('#trans_trand_care').prop('checked')); } $("#trans_trand_care").click(function () { var dependents = [$('#med_reconc_perf').prop('checked'), $('#soc_provided').prop('checked')];
            if ($('#trans_trand_care').prop('checked')) {
                var mode = "add";
                // Enable the reconciliation checkbox
                $("#med_reconc_perf").removeAttr("disabled");
                $("#soc_provided").removeAttr("disabled");
            } else {
                var mode = "remove";
                //Disable the reconciliation checkbox (also uncheck it if applicable)
                $("#med_reconc_perf").attr("disabled", true);
                $("#med_reconc_perf").prop("checked", false);
                $("#soc_provided").attr("disabled", true);
                $("#soc_provided").prop("checked", false);
            }
            var box = $('#trans_trand_care'); lockAmcTrio(); top.restoreSession();
            $.post("../../../library/ajax/amc_misc_data.php",
                {
                    amc_id: "med_reconc_amc",
                    complete: false,
                    mode: mode,
                    patient_id: <?php echo js_escape($pid); ?>,
                    object_category: "form_encounter",
                    object_id: <?php echo js_escape($encounter); ?>,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                }
            ).fail(function () { box.prop('checked', mode !== 'add'); $('#med_reconc_perf').prop('checked', dependents[0]); $('#soc_provided').prop('checked', dependents[1]); alert(xl('Unable to save the change.')); }).always(unlockAmcTrio);
        });

        $("#med_reconc_perf").click(function () {
            if ($('#med_reconc_perf').prop('checked')) {
                var mode = "complete";
            } else {
                var mode = "incomplete";
            }
            var box = $('#med_reconc_perf'); lockAmcTrio(); top.restoreSession();
            $.post("../../../library/ajax/amc_misc_data.php",
                {
                    amc_id: "med_reconc_amc",
                    complete: true,
                    mode: mode,
                    patient_id: <?php echo js_escape($pid); ?>,
                    object_category: "form_encounter",
                    object_id: <?php echo js_escape($encounter); ?>,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                }
            ).fail(function () { box.prop('checked', mode !== 'complete'); alert(xl('Unable to save the change.')); }).always(unlockAmcTrio);
        });
        $("#soc_provided").click(function () {
            if ($('#soc_provided').prop('checked')) {
                var mode = "soc_provided";
            } else {
                var mode = "no_soc_provided";
            }
            var box = $('#soc_provided'); lockAmcTrio(); top.restoreSession();
            $.post("../../../library/ajax/amc_misc_data.php",
                {
                    amc_id: "med_reconc_amc",
                    complete: true,
                    mode: mode,
                    patient_id: <?php echo js_escape($pid); ?>,
                    object_category: "form_encounter",
                    object_id: <?php echo js_escape($encounter); ?>,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                }
            ).fail(function () { box.prop('checked', mode !== 'soc_provided'); alert(xl('Unable to save the change.')); }).always(unlockAmcTrio);
        });

        $(".deleteme").click(function (evt) {
            deleteme();
            evt.stopPropogation();
        });

        <?php
        // If the user was not just asked about orphaned orders, build javascript for that.
        if (!isset($_GET['attachid'])) {
            $ares = sqlStatement(
                "SELECT procedure_order_id, date_ordered " .
                "FROM procedure_order WHERE " .
                "patient_id = ? AND encounter_id = 0 AND activity = 1 " .
                "ORDER BY procedure_order_id",
                [$pid]
            );
            echo "  // Ask about attaching orphaned orders to this encounter.\n";
            echo "  var attachid = '';\n";
            while ($arow = sqlFetchArray($ares)) {
                $orderid = $arow['procedure_order_id'];
                $orderdate = $arow['date_ordered'];
                echo "  if (confirm(" . xlj('There is a lab order') . " + ' ' + " . js_escape($orderid) . " + ' ' + " .
                    xlj('dated') . " + ' ' + " . js_escape($orderdate) . " + ' ' + " .
                    xlj('for this patient not yet assigned to any encounter.') . " + ' ' + " .
                    xlj('Assign it to this one?') . ")) attachid += " . js_escape($orderid . ",") . ";\n";
            }
            echo "  if (attachid) location.href = 'forms.php?attachid=' + encodeURIComponent(attachid);\n";
        }
        ?>

        <?php if ($reviewMode) { ?>
        $("body table:first").hide();
        $(".encounter-summary-column").hide();
        $(".btn").hide();
        $(".encounter-summary-column:first").show();
        $(".title:first").text(<?php echo xlj("Review Encounter"); ?> +" (" + <?php echo js_escape($encounter); ?> +")");
        <?php } ?>
    });

    // Process click on Delete link.
    function deleteme() {
        const params = new URLSearchParams({
            csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>,
            encounterid: <?php echo js_escape($encounter); ?>
        });
        dlgopen('../deleter.php?' + params.toString(), '_blank', 500, 200, '', '', {
            allowResize: false,
            allowDrag: true,
        });
        return false;
    }

    // create new follow-up Encounter.
    function createFollowUpEncounter() {

        <?php
        $result = sqlQuery("SELECT * FROM form_encounter WHERE pid = ? AND encounter = ?", [
            $session->get('pid'),
            $encounter
        ]);
        $encounterId = (!empty($result['parent_encounter_id'])) ? $result['parent_encounter_id'] : $result['id'];
        ?>
        var data = {encounterId: '<?php echo attr($encounterId); ?>', mode: 'follow_up_encounter'};
        top.window.parent.newEncounter(data);
    }


    // Called by the deleter.php window on a successful delete.
    function imdeleted(EncounterId) {
        top.window.parent.left_nav.removeOptionSelected(EncounterId);
        top.window.parent.left_nav.clearEncounter();
        top.encounterListInEncounterTab();
    }

    // Called to open the data entry form a specified encounter form instance.
    function openEncounterForm(formdir, formname, formid) {
        const params = new URLSearchParams({
            id: formid,
            formname: formdir
        });
        const url = <?php echo js_escape($rootdir); ?> +'/patient_file/encounter/view_form.php?' + params;
        if (formdir == 'newpatient' || !parent.twAddFrameTab) {
            top.restoreSession();
            location.href = url;
        } else {
            parent.twAddFrameTab('enctabs', formname, url);
        }
        return false;
    }

    // Called when an encounter form may changed something that requires a refresh here.
    function refreshVisitDisplay() {
        location.href = <?php echo js_escape($rootdir); ?> +'/patient_file/encounter/forms.php';
    }

</script>

<style>
  div.tab {
    min-height: 50px;
    padding: 8px;
  }

  div.formname {
    float: left;
    min-width: 160px;
    padding: 0;
    margin: 0;
  }

  .encounter-summary-container {
    float: left;
    width: 100%;
  }

  .encounter-summary-column {
    width: 33.3%;
    float: left;
    display: inline;
    margin-top: 10px;
  }

  #sddm {
    margin: 0;
    padding: 0;
    z-index: 30;
  }

  button:focus {
    outline: none;
  }

  button::-moz-focus-inner {
    border: 0;
  }
</style>

<!-- *************** -->
<!-- Form menu start -->
<script>

    function openNewForm(sel, label) {
        top.restoreSession();
        const url = new URL(sel, window.location.origin);
        const formName = url.searchParams.get('formname');
        if (formName == 'newpatient') {
            // TBD: Make this work when it's not the first frame.
            parent.frames[0].location.href = sel;
        } else {
            if (formName == 'questionnaire_assessments') {
                const params = new URLSearchParams({ questionnaire_form: label });
                sel += "&" + params;
            }
            parent.twAddFrameTab('enctabs', label, sel);
        }
    }

    function toggleFrame1(fnum) {
        top.frames['left_nav'].document.forms[0].cb_top.checked = false;
        top.window.parent.left_nav.toggleFrame(fnum);
    }
</script>
<script>

    var timeout = 500;
    var closetimer = 0;
    var ddmenuitem = 0;
    var oldddmenuitem = 0;
    var flag = 0;

    // open hidden layer
    function mopen(id) {
        // cancel close timer
        //mcancelclosetime();

        flag = 10;

        // close old layer
        //if(ddmenuitem) ddmenuitem.style.visibility = 'hidden';
        //if(ddmenuitem) ddmenuitem.style.display = 'none';

        // get new layer and show it
        oldddmenuitem = ddmenuitem;
        ddmenuitem = document.getElementById(id);
        if ((ddmenuitem.style.visibility == '') || (ddmenuitem.style.visibility == 'hidden')) {
            if (oldddmenuitem) {
                oldddmenuitem.style.visibility = 'hidden';
                oldddmenuitem.style.display = 'none';
            }
            ddmenuitem.style.visibility = 'visible';
            ddmenuitem.style.display = 'block';
        } else {
            ddmenuitem.style.visibility = 'hidden';
            ddmenuitem.style.display = 'none';
        }
    }

    // close showed layer
    function mclose() {
        if (flag === 10) {
            flag = 11;
            return;
        }
        if (ddmenuitem) {
            ddmenuitem.style.visibility = 'hidden';
            ddmenuitem.style.display = 'none';
        }
    }

    // close layer when click-out
    document.onclick = mclose;

    //=================================================
    function findPosX(id) {
        obj = document.getElementById(id);
        var curleft = 0;
        if (obj.offsetParent) {
            while (1) {
                curleft += obj.offsetLeft;
                if (!obj.offsetParent) {
                    break;
                }
                obj = obj.offsetParent;
            }
        } else if (obj.x) {
            curleft += obj.x;
        }

        PropertyWidth = document.getElementById(id).offsetWidth;
        if (PropertyWidth > curleft) {
            document.getElementById(id).style.left = 0;
        }
    }

    function findPosY(obj) {
        var curtop = 0;
        if (obj.offsetParent) {
            while (1) {
                curtop += obj.offsetTop;
                if (!obj.offsetParent) {
                    break;
                }
                obj = obj.offsetParent;
            }
        } else if (obj.y) {
            curtop += obj.y;
        }
        return curtop;
    }
</script>

</head>
<body>
<nav>
    <?php // DYNAMIC FORM RETRIEVAL
    // Which questionnaires this encounter may use is an assignment question, answered in
    // one place for every surface. Non-questionnaire forms are returned untouched.
    //
    // A null scope means "cannot answer for this axis", which matches every assignment
    // rather than only the unscoped ones — a group encounter has no form_encounter row,
    // and must not silently lose its questionnaires because of it.
    //
    // $encounter rather than the session value: review mode reassigns it from review_id
    // above, and the scope has to describe the encounter actually on screen.
    $encounterAvailabilityPid = is_numeric($pid) ? (int)$pid : null;
    $encounterAvailabilityEncounter = is_numeric($encounter) ? (int)$encounter : null;
    $encounterAvailabilityVisitCategoryId = null;
    $encounterAvailabilityFacility = null;
    $encounterAvailabilityProvider = null;
    if ($encounterAvailabilityEncounter !== null && $attendant_type === 'pid') {
        // facility and provider describe the visit, not the person looking at it, so both
        // come off the encounter row alongside the visit category — one query, three scopes
        $encounterScopeRow = QueryUtils::querySingleRow(
            "SELECT `pc_catid`, `facility_id`, `provider_id`
               FROM `form_encounter` WHERE `encounter` = ?",
            [$encounterAvailabilityEncounter]
        );
        if (is_array($encounterScopeRow)) {
            $encounterAvailabilityVisitCategoryId = is_numeric($encounterScopeRow['pc_catid'] ?? null)
                ? (int)$encounterScopeRow['pc_catid']
                : null;
            $encounterAvailabilityFacility = is_numeric($encounterScopeRow['facility_id'] ?? null)
                ? (int)$encounterScopeRow['facility_id']
                : null;
            $encounterAvailabilityProvider = is_numeric($encounterScopeRow['provider_id'] ?? null)
                ? (int)$encounterScopeRow['provider_id']
                : null;
        }
    }
    $questionnaireAvailability = new QuestionnaireAvailabilityService(SessionWrapperFactory::getInstance(), EventAuditLogger::getInstance(), ServiceContainer::getLogger());
    $questionnaireContext = new AvailabilityContext(
        QuestionnaireSurface::Encounter,
        pid: $encounterAvailabilityPid,
        encounter: $encounterAvailabilityEncounter,
        visitCategoryId: $encounterAvailabilityVisitCategoryId,
        facility: $encounterAvailabilityFacility,
        provider: $encounterAvailabilityProvider,
    );
    $old_category = '';
    $DivId = 1;

    // To see if the encounter is locked. If it is, no new forms can be created,
    // except its billing forms (LockedEncounterBillingForms).
    $encounterLocked = false;
    $billingForms = new LockedEncounterBillingForms(OEGlobalsBag::getInstance()->getBoolean('lock_esign_individual'));
    if (
        $esignApi->lockEncounters() &&
        OEGlobalsBag::getInstance()->has('encounter') &&
        !empty(OEGlobalsBag::getInstance()->get('encounter'))
    ) {
        $esign = $esignApi->createEncounterESign(OEGlobalsBag::getInstance()->get('encounter'));
        if ($esign->isLocked()) {
            $encounterLocked = true;
        }
    }

    $hideMiscBilling = $billingForms->hidesMiscBillingFromMenu(
        is_numeric($encounter) ? (int) $encounter : null,
        EncounterSessionUtil::getEncounter(),
        $reviewMode
    );

    // Convert the flat list of menu items into a multi-dimensional array based on the category
    // decide what will be displayed (name or nickname)
    $eventDispatcher->addListener(EncounterMenuEvent::MENU_RENDER, function (EncounterMenuEvent $menuEvent) use ($encounterLocked, $billingForms, $hideMiscBilling, $questionnaireAvailability, $questionnaireContext): EncounterMenuEvent {
        $menuArray = $menuEvent->getMenuData();
        $reg = $questionnaireAvailability->filterEncounterFormRows(
            getFormsByCategory(),
            $questionnaireContext
        );
        // Check sensitivity from the appropriate table based on encounter type
        $sensitivityQuery = ($attendant_type ?? 'pid') === 'pid'
            ? "SELECT sensitivity FROM form_encounter WHERE encounter = ?"
            : "SELECT sensitivity FROM form_groups_encounter WHERE encounter = ?";
        $sensitivity = sqlQuery($sensitivityQuery, [OEGlobalsBag::getInstance()->get("encounter") ?? null])['sensitivity'] ?? null;
        $pass_sens = true;
        if (($sensitivity && !AclMain::aclCheckCore('sensitivities', $sensitivity))) {
            $pass_sens = false;
        }
        foreach ($reg as $item) {
            // filterEncounterFormRows() returns array rows, so no is_array() guard here.
            $directory = is_string($item['directory'] ?? null) ? $item['directory'] : '';
            if ($encounterLocked && !$billingForms->isBillingForm($directory)) {
                continue;
            }
            if ($hideMiscBilling && $directory === 'misc_billing_options') {
                continue;
            }
            $tmp = explode('|', (string) $item['aco_spec']);
            if ($pass_sens) {
                if (!empty($tmp[1])) {
                    if (!AclMain::aclCheckCore($tmp[0], $tmp[1], '', 'write') && !AclMain::aclCheckCore($tmp[0], $tmp[1], '', 'addonly')) {
                        continue;
                    }
                }
            } else {
                continue;
            }

            $_cat = trim($item['category'] ?? '');
            $_cat = ($_cat == '') ? xl("Miscellaneous") : xl($_cat);
            $item['displayText'] = (trim($item['nickname'] ?? '') != '') ? trim($item['nickname'] ?? '') : trim($item['name'] ?? '');
            unset($item['category']);
            unset($item['name']);
            unset($item['nickname']);
            $menuArray[$_cat]['children'][] = $item;
        }
        $menuEvent->setMenuData($menuArray);
        return $menuEvent;
    });

    if (!$encounterLocked) {
        // Zend Module hooks
        $eventDispatcher->addListener(EncounterMenuEvent::MENU_RENDER, function (EncounterMenuEvent $menuEvent): EncounterMenuEvent {
            $module_query = sqlStatement("SELECT msh.*, ms.menu_name, ms.path, m.mod_ui_name, m.type
        FROM modules_hooks_settings AS msh
        LEFT OUTER JOIN modules_settings AS ms ON obj_name=enabled_hooks AND ms.mod_id=msh.mod_id
        LEFT OUTER JOIN modules AS m ON m.mod_id=ms.mod_id
        WHERE fld_type=3
            AND mod_active=1
            AND sql_run=1
            AND attached_to='encounter'
        ORDER BY mod_id");

            $menuData = $menuEvent->getMenuData();

            while ($row = sqlFetchArray($module_query)) {
                $_cat = $row['mod_ui_name'];
                if ($row['type'] == 0) {
                    $modulePath = OEGlobalsBag::getInstance()->get('customModDir');
                    $added = "";
                } else {
                    $modulePath = OEGlobalsBag::getInstance()->get('zendModDir');
                    $added = "index";
                }

                $relativeLink = "../../modules/{$modulePath}/public/{$row['path']}";
                $row['menu_name'] = $row['menu_name'] ?: "No_Name";
                $row['href'] = $relativeLink;
                $menuData[$_cat]['children'][] = $row;
            }

            $menuEvent->setMenuData($menuData);
            return $menuEvent;
        });
    }

    $dateres = getEncounterDateByEncounter($encounter);
    $encounter_date = date("Y-m-d", strtotime((string) $dateres["date"]));
    $providerIDres = getProviderIdOfEncounter($encounter);
    $providerNameRes = getProviderName($providerIDres, false);

    // Check for group encounter
    if ($attendant_type == 'pid' && is_numeric($pid)) {
        $groupEncounter = false;
        $result = getPatientData($pid, "fname,lname");
        $patientName = getPatientFullNameAsString($pid);
    } else {
        $groupEncounter = true;
        $result = getGroup($groupId);
        $patientName = $result['group_name'];
    }

    $encounterMenuEvent = new EncounterMenuEvent();
    $menu = $eventDispatcher->dispatch($encounterMenuEvent, EncounterMenuEvent::MENU_RENDER);

    $t = ServiceContainer::getTwig();
    echo $t->render('encounter/forms/navbar.html.twig', [
        'encounterDate' => oeFormatShortDate($encounter_date),
        'patientName' => $patientName,
        'isAdminSuper' => AclMain::aclCheckCore("admin", "super"),
        'enableFollowUpEncounters' => OEGlobalsBag::getInstance()->getBoolean('enable_follow_up_encounters'),
        // there may be valid reasons to allow menu items to be added even if the encounter is locked,
        // so we pass that information to the template instead of blocking menu rendering entirely.
        'menuArray' => $menu->getMenuData(),
        'encounter' => (int) $encounter, // @phpstan-ignore cast.int ($encounter comes from global scope)
        'pid' => $pid,
        'encounterLocked' => $encounterLocked,
    ]);
    ?>

    <div id="encounter_forms" class="container-xl">
        <div class='encounter-summary-container'>
            <?php
            $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
            $event = new EncounterFormsListRenderEvent($session->get('encounter'), $attendant_type);
            $event->setGroupId($groupId ?? null);
            $event->setPid($pid ?? null);
            $dispatcher->dispatch($event, EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_PRE);
            ?>
            <div class='encounter-summary-column'>
                <div>
                    <?php
                    $pass_sens_squad = true;
                    // fetch acl for category of given encounter
                    $pc_catid = fetchCategoryIdByEncounter($encounter);
                    $postCalendarCategoryACO = AclMain::fetchPostCalendarCategoryACO($pc_catid);
                    if ($postCalendarCategoryACO) {
                        $postCalendarCategoryACO = explode('|', (string) $postCalendarCategoryACO);
                        $authPostCalendarCategory = AclMain::aclCheckCore($postCalendarCategoryACO[0], $postCalendarCategoryACO[1]);
                        $authPostCalendarCategoryWrite = AclMain::aclCheckCore($postCalendarCategoryACO[0], $postCalendarCategoryACO[1], '', 'write');
                    } else { // if no aco is set for category
                        $authPostCalendarCategory = true;
                        $authPostCalendarCategoryWrite = true;
                    }

                    // Check for no access to the encounter's sensitivity level.
                    // Use appropriate table based on whether this is a patient or group encounter
                    if ($attendant_type === 'pid') {
                        $sensitivity = (new EncounterService())->getSensitivity($pid, $encounter);
                    } else {
                        $sensitivityResult = sqlQuery("SELECT sensitivity FROM form_groups_encounter WHERE encounter = ?", [$encounter]);
                        $sensitivity = $sensitivityResult['sensitivity'] ?? null;
                    }
                    if (($sensitivity && !AclMain::aclCheckCore('sensitivities', $sensitivity)) || (!$authPostCalendarCategory ?? '')) {
                        $pass_sens_squad = false;
                    }
                    ?>
                </div>
                <div style='margin-top: 8px;'>
                    <?php
                    // ESign for entire encounter
                    $esign = $esignApi->createEncounterESign($encounter);
                    if ($esign->isButtonViewable()) {
                        echo $esign->buttonHtml();
                    }
                    ?>

                </div>
            </div>

            <div class='encounter-summary-column'>
                <?php if ($esign->isLogViewable()) {
                    $esign->renderLog();
                } ?>
            </div>
            <div class='encounter-summary-column'>
                <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_amc_prompting')) { ?>
                    <div class="float-right border border-dark mb-2">
                        <a class="btn btn-link p-0 m-1 float-right" data-toggle="collapse" data-target="#amc-requires"><?php echo xlt('AMC Requires') . ($canRecordAmc ? '' : '<span id="amc-read-only" hidden></span>'); ?></a>
                        <div id="amc-requires" class="float-left m-2 collapse">
                            <table>
                                <tr>
                                    <td>
                                        <?php // Display the education resource checkbox (AMC prompting)
                                        $itemAMC = amcCollect("patient_edu_amc", $pid, 'form_encounter', $encounter);
                                        ?>
                                        <?php if (!(empty($itemAMC))) { ?>
                                            <input type="checkbox" id="prov_edu_res" checked />
                                        <?php } else { ?>
                                            <input type="checkbox" id="prov_edu_res" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Provided Education Resource(s)?') ?></span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <?php // Display the Provided Clinical Summary checkbox (AMC prompting)
                                        $itemAMC = amcCollect("provide_sum_pat_amc", $pid, 'form_encounter', $encounter);
                                        ?>
                                        <?php if (!(empty($itemAMC))) { ?>
                                            <input type="checkbox" id="provide_sum_pat_flag" checked />
                                        <?php } else { ?>
                                            <input type="checkbox" id="provide_sum_pat_flag" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Provided Clinical Summary?') ?></span>
                                    </td>
                                </tr>
                                <?php // Display the medication reconciliation checkboxes (AMC prompting)
                                $itemAMC = amcCollect("med_reconc_amc", $pid, 'form_encounter', $encounter);
                                ?>
                                <?php if (!(empty($itemAMC))) { ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" id="trans_trand_care" checked />
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Transition/Transfer of Care?') ?></span>
                                    </td>
                                </tr>
                            </table>
                            <table class="ml-4">
                                <tr>
                                    <td>
                                        <?php if (!(empty($itemAMC['date_completed']))) { ?>
                                            <input type="checkbox" id="med_reconc_perf" checked />
                                        <?php } else { ?>
                                            <input type="checkbox" id="med_reconc_perf" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Medication Reconciliation Performed?') ?></span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <?php if (!(empty($itemAMC['soc_provided']))) { ?>
                                            <input type="checkbox" id="soc_provided" checked />
                                        <?php } else { ?>
                                            <input type="checkbox" id="soc_provided" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Summary Of Care Provided?') ?></span>
                                    </td>
                                </tr>
                            </table>
                                <?php } else { ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" id="trans_trand_care" />
                                    </td>
                                    <td>
                                        <span class="text"><?php echo xlt('Transition/Transfer of Care?') ?></span>
                                    </td>
                                </tr>
                                </table>
                                <table class="ml-4">
                                    <tr>
                                        <td>
                                            <input type="checkbox" id="med_reconc_perf" disabled />
                                        </td>
                                        <td>
                                            <span class="text"><?php echo xlt('Medication Reconciliation Performed?') ?></span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td>
                                            <input type="checkbox" id="soc_provided" disabled />
                                        </td>
                                        <td>
                                            <span class="text"><?php echo xlt('Summary of Care Provided?') ?></span>
                                        </td>
                                    </tr>
                                </table>
                                <?php } ?>
                        </div>
                    </div>
                <?php } ?>
            </div>

        </div>

        <!-- Get the documents tagged to this encounter and display the links and notes as the tooltip -->
        <?php
        if ($attendant_type == 'pid') {
            $docs_list = getDocumentsByEncounter($pid, $session->get('encounter'));
        } else {
            // already doesn't exist document for therapy groups
            $docs_list = [];
        }
        if ($docs_list !== null && $docs_list !== []) {
            ?>
            <div class='enc_docs'>
                <span class="font-weight-bold"><?php echo xlt("Document(s)"); ?>:</span>
                <?php
                foreach ($docs_list as $doc_iter) {
                    $doc_url = OEGlobalsBag::getInstance()->getWebRoot() . '/controller.php?' . QueryString::buildUntyped(['controller' => 'document', 'action' => 'view', 'patient_id' => $pid, 'document_id' => $doc_iter['id']]);
                    // Get notes for this document.
                    $queryString = "SELECT GROUP_CONCAT(note ORDER BY date DESC SEPARATOR '|') AS docNotes, GROUP_CONCAT(date ORDER BY date DESC SEPARATOR '|') AS docDates
        FROM notes WHERE foreign_id = ? GROUP BY foreign_id";
                    $noteData = sqlQuery($queryString, [$doc_iter['id']]);
                    $note = '';
                    if ($noteData) {
                        $notes = explode("|", (string) $noteData['docNotes']);
                        $dates = explode("|", (string) $noteData['docDates']);
                        for ($i = 0, $iMax = count($notes); $i < $iMax; $i++) {
                            $note .= oeFormatShortDate(date('Y-m-d', strtotime($dates[$i]))) . " : " . $notes[$i] . "\n";
                        }
                    }
                    ?>
                    <a href="<?php echo attr($doc_url); ?>" style="font-size: small;" onsubmit="return top.restoreSession()"><?php echo text($doc_iter['document_name']) . ": " . text(basename((string) $doc_iter['name'])); ?></a>
                    <?php if ($note != '') { ?>
                        <a href="javascript:void(0);" title="<?php echo attr($note); ?>"><img src="<?php echo OEGlobalsBag::getInstance()->getKernel()->getImagesRelative(); ?>/info.png" /></a>
                    <?php } ?>
                <?php } ?>
            </div>
        <?php } ?>

        <?php
        if (
            $pass_sens_squad &&
            ($result = (new FormService())->getFormByEncounter(
                $attendant_id,
                $encounter,
                "id, date, form_id, form_name, formdir, user, deleted",
                "",
                "FIND_IN_SET(formdir,'newpatient') DESC, form_name, date DESC"
            ))
        ) {
            echo "<div class='w-100' id='partable'>";
            $divnos = 1;
            $lbfMayPrint = false;
            if (!$is_group) {
                $printPid = \OpenEMR\Services\LBF\Values::asInt($pid);
                $printEncounter = \OpenEMR\Services\LBF\Values::asInt($encounter);
                if ($printPid > 0 && $printEncounter > 0) {
                    $lbfPolicy = (new \OpenEMR\Services\LBF\LbfReader())->encounterPolicy($printPid, $printEncounter);
                    $lbfMayPrint = is_array($lbfPolicy)
                        && \OpenEMR\Services\LBF\OpenForm::mayOpenEncounter($lbfPolicy);
                }
            } else {
                $lbfMayPrint = AclMain::aclCheckCore('admin', 'super')
                    || AclMain::aclCheckCore('groups', 'glog', '', ['view', 'write']);
            }
            foreach ($result as $iter) {
                $formdir = $iter['formdir'];

                // skip forms whose 'deleted' flag is set to 1
                if ($iter['deleted'] == 1) {
                    continue;
                }

                $aco_spec = false;

                if (str_starts_with((string) $formdir, 'LBF')) {
                    // Skip LBF forms that we are not authorized to see.
                    $lrow = sqlQuery(
                        "SELECT grp_aco_spec " .
                        "FROM layout_group_properties WHERE " .
                        "grp_form_id = ? AND grp_group_id = '' AND grp_activity = 1",
                        [$formdir]
                    );
                    if (!empty($lrow)) {
                        if (!empty($lrow['grp_aco_spec'])) {
                            $aco_spec = explode('|', (string) $lrow['grp_aco_spec']);
                            if (!AclMain::aclCheckCore($aco_spec[0], $aco_spec[1])) {
                                continue;
                            }
                        }
                    }
                } else {
                    // Skip non-LBF forms that we are not authorized to see.
                    $tmp = getRegistryEntryByDirectory($formdir, 'aco_spec');
                    if (!empty($tmp['aco_spec'])) {
                        $aco_spec = explode('|', (string) $tmp['aco_spec']);
                        if (!AclMain::aclCheckCore($aco_spec[0], $aco_spec[1])) {
                            continue;
                        }
                    }
                }

                $form_class_list = (strtolower(substr((string) $iter['form_name'], 0, 5)) === 'camos') ? "" : "text onerow";
                echo '<div id="' . attr($formdir) . '~' . attr($iter['form_id']) . '" title="' . xla("Edit Form") . '" class="form-holder ' . $form_class_list . '">';

                $acl_groups = AclMain::aclCheckCore("groups", "glog", false, 'write');
                $user = (new UserService())->getUserByUsername($iter['user']);

                $form_name = ($formdir == 'newpatient') ? xl('Visit Summary') : xl_form_title($iter['form_name']);

                // Create the ESign instance for this form
                $esign = $esignApi->createFormESign($iter['id'], $formdir, $encounter);

                // Figure out the correct author (encounter authors are the '$providerNameRes', while other
                // form authors are the '$user['fname'] . "  " . $user['lname']').
                $form_author = ($formdir == 'newpatient') ? $providerNameRes :
                    ($user['fname'] ?? '') . " " .
                    (($user['mname'] ?? '') ? $user['mname'] . " " : " ") .
                    ($user['lname'] ?? '') .
                    (($user['suffix'] ?? '') ? ", " . $user['suffix'] : '') .
                    (($user['valedictory'] ?? '') ? ", " . ($user['valedictory']) : '');
                $div_nums_attr = attr($divnos);
                $title = xla("Expand/Collapse this form");
                $display = text($form_name) . " " . xlt("by") . " " . text($form_author);
                $author_text = text($form_author);
                $by_text = xlt("by");
                $chevron = "fa-chevron-down";
                $form_text = text($form_name);
                echo <<<HTML
    <div class="form-header border-bottom border-dark w-100 d-flex align-items-center justify-content-between">
        <button class="btn btn-sm btn-text" data-toggle="collapse" data-target="#divid_{$div_nums_attr}" title="{$title}">
            <i class="fa fa-fw {$chevron}"></i>
        </button>
        <div class="form_header flex-fill">
            <a href="#" data-toggle="collapse" data-target="#divid_{$div_nums_attr}" class="" id="aid_{$div_nums_attr}">
                <h5 class="mb-0">{$form_text} <small class="text-muted">({$by_text} {$author_text})</small></h5>
            </a>
        </div>
        <div>
            <div class='form_header_controls btn-group' role='group'>
    HTML;

                // If the form is locked, it is no longer editable. A billing form
                // locked only by the encounter's signature stays editable; one
                // signed and locked on its own does not.
                $formLocked = $esign->isLocked();
                $formsId = is_array($iter) ? ($iter['id'] ?? null) : null;
                if ($formLocked && $encounterLocked && is_string($formdir) && $billingForms->isBillingForm($formdir) && is_numeric($formsId)) {
                    $formLocked = $billingForms->isLockedOnItsOwn((int) $formsId);
                }
                if ($formLocked) {
                    echo "<a href='#' class='btn btn-text btn-sm form-edit-button-locked' id='form-edit-button-" . attr($formdir) . "-" . attr($iter['id']) . "'><i class='fa fa-lock fa-fw'></i>&nbsp;" . xlt('Locked') . "</a>";
                } else {
                    if (
                        ((!$aco_spec || AclMain::aclCheckCore($aco_spec[0], $aco_spec[1], '', 'write')) && $is_group == 0 && $authPostCalendarCategoryWrite)
                        || (((!$aco_spec || AclMain::aclCheckCore($aco_spec[0], $aco_spec[1], '', 'write')) && $is_group && AclMain::aclCheckCore("groups", "glog", false, 'write')) && $authPostCalendarCategoryWrite)
                    ) {
                        echo "<a class='btn btn-text btn-sm form-edit-button btn-edit' " .
                            "id='form-edit-button-" . attr($formdir) . "-" . attr($iter['id']) . "' " .
                            "href='#' " .
                            "title='" . xla('Edit this form') . "' " .
                            'onclick="return openEncounterForm(' . attr_js($formdir) . ", " .
                            attr_js($form_name) . ", " . attr_js($iter['form_id']) . ')">';
                        echo "" . xlt('Edit') . "</a>";
                    }
                }

                if (($esign->isButtonViewable() && $is_group == 0 && $authPostCalendarCategoryWrite) || ($esign->isButtonViewable() && $is_group && AclMain::aclCheckCore("groups", "glog", false, 'write') && $authPostCalendarCategoryWrite)) {
                    if (!$aco_spec || AclMain::aclCheckCore($aco_spec[0], $aco_spec[1], '', 'write')) {
                        echo $esign->buttonHtml();
                    }
                }

                if (str_starts_with((string) $formdir, 'LBF') && $lbfMayPrint) {
                    // A link for a nice printout of the LBF
                    echo "<a target='_blank' " .
                        "href='" . attr($rootdir . '/forms/LBF/printable.php?' . QueryString::buildUntyped([
                            'formname' => $formdir,
                            'formid' => $iter['form_id'],
                            'visitid' => $encounter,
                            'patientid' => $pid,
                        ])) .
                        "' class='btn btn-text btn-sm' title='" . xla('Print this form') .
                        "' onclick='top.restoreSession()'>" . xlt('Print') . "</a>";
                }

                if (AclMain::aclCheckCore('admin', 'super')) {
                    if ($formdir != 'newpatient' && $formdir != 'newGroupEncounter') {
                        // a link to delete the form from the encounter
                        echo "<a href='" . attr($rootdir . '/patient_file/encounter/delete_form.php?' . QueryString::buildUntyped([
                            'formname' => $formdir,
                            'id' => $iter['id'],
                            'encounter' => $encounter,
                            'pid' => $pid,
                        ])) .
                            "' class='btn btn-text btn-sm btn-delete' title='" . xla('Delete this form') . "' onclick='top.restoreSession()'>" . xlt('Delete') . "</a>";
                    }
                }

                echo "</div>\n"; // Form header controls
                echo "</div>"; // Form header controls holding div
                echo "</div>\n"; // Header closing
                echo "<div class='form-detail formrow'><div id='divid_" . attr($divnos) . "' class='mb-5 collapse " . attr($expand_default) . "' ";
                echo "class='tab'>";

                // Use the form's report.php for display.  Forms with names starting with LBF
                // are list-based forms sharing a single collection of code.
                $reportRenderer = new FormReportRenderer($formLocator);
                $reportColumns = 2;
                $reportRenderer->renderReport($formdir, 'forms.php', $attendant_id, $encounter, $reportColumns, $iter['form_id']);

                if ($esign->isLogViewable()) {
                    $esign->renderLog();
                }

                echo "</div></div></div>";
                ++$divnos;
            }
            echo "</div>";
        }
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $event = new EncounterFormsListRenderEvent($session->get('encounter'), $attendant_type);
        $event->setGroupId($groupId ?? null);
        $event->setPid($pid ?? null);
        $dispatcher->dispatch($event, EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_POST);
        echo (!$pass_sens_squad ? xlt("Not authorized to view this encounter") : '') . $event->getMarkup();
        ?>

    </div> <!-- end large encounter_forms DIV -->
    <script>
        function toggleChevron(e) {
            let i = e.target.closest('.form-holder').querySelector('i');
            let o = (i.classList.contains('fa-chevron-right')) ? 'fa-chevron-right' : 'fa-chevron-down';
            let n = (o == "fa-chevron-right") ? "fa-chevron-down" : "fa-chevron-right";
            i.classList.replace(o, n);
        }

        $('.form-detail div').on('show.bs.collapse', toggleChevron);
        $('.form-detail div').on('hide.bs.collapse', toggleChevron);
    </script>
</body>
</html>
