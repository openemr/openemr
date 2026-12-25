<?php

/**
 * Provides manual administration of codes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Sherwin Gaddis <sherwin.gaddis@gmail.com>
 * @copyright Copyright (c) 2015-2017, 2022 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2021 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2025 Sherwin Gaddis <sherwin.gaddis@gmail.com> (updated look and feel)
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
require_once("../../../custom/code_types.inc.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\FormatMoney;
use OpenEMR\Common\Utils\PaginationUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Icd10\Icd10DxCodeForms;


// gacl control
$thisauthview = AclMain::aclCheckCore('admin', 'superbill', false, 'view');
$thisauthwrite = AclMain::aclCheckCore('admin', 'superbill', false, 'write');

if (!$thisauthwrite && !$thisauthview) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/superbill: Codes", xl("Codes"));
}
// For revenue codes
$institutional = OEGlobalsBag::getInstance()->getBoolean('ub04_support');

// Translation for form fields.
function ffescape($field): string
{
    $field = add_escape_custom($field);
    return trim($field);
}

/** @var array<string, array<string, mixed>> $code_types */
$code_types = OEGlobalsBag::getInstance()->get('code_types');

$alertmsg = '';
$pagesize = 100;
$mode = $_POST['mode'] ?? null;
$code_id = 0;
$related_code = '';
$active = 1;
$reportable = 0;
$financial_reporting = 0;
$revenue_code = '';
$code = '';
$code_type = '';
$code_type_name_external = '';
$modifier = '';
$taxrates = '';
$res = false;
$filter_key = [];

if (isset($mode) && $thisauthwrite) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    $code_id = empty($_POST['code_id']) ? '' : $_POST['code_id'] + 0;
    $code = $_POST['code'];
    $code_type = $_POST['code_type'];
    $modifier = $_POST['modifier'];
    // Save an ICD-10 "I10." as "I10" so it joins to the cleaned formatted_dx_code.
    $icd10_type = $code_types['ICD10']['id'] ?? null;
    $is_icd10 = is_numeric($code_type) && is_numeric($icd10_type) && $code_type == $icd10_type;
    $is_save = $mode == "add" || $mode == "modify_complete";
    if ($is_icd10 && $is_save && is_string($code)) {
        $code = Icd10DxCodeForms::savedCode(
            $code,
            function (string $undotted) use ($code_type, $modifier, $code_id): bool {
                $count = QueryUtils::fetchSingleValue(
                    'SELECT COUNT(*) AS `count` FROM `codes` WHERE `code_type` = ? AND `code` = ? AND `modifier` = ? AND `id` != ?',
                    'count',
                    [$code_type, $undotted, $modifier, $code_id === '' ? 0 : $code_id],
                );
                return is_numeric($count) && $count > 0;
            },
        );
    }
    // The code this request saves, for the history record.
    $saved_code = $code;
    $code_text = $_POST['code_text'];
    $superbill = $_POST['form_superbill'];
    $related_code = $_POST['related_code'];
    $cyp_factor = is_numeric($_POST['cyp_factor']) ? $_POST['cyp_factor'] + 0 : 0;
    $active = empty($_POST['active']) ? 0 : 1;
    $reportable = empty($_POST['reportable']) ? 0 : 1; // dx reporting
    $financial_reporting = empty($_POST['financial_reporting']) ? 0 : 1; // financial service reporting
    $revenue_code = $_POST['revenue_code'] ?? '';

    $taxrates = "";
    if (!empty($_POST['taxrate'])) {
        foreach ($_POST['taxrate'] as $key => $value) {
            $taxrates .= "$key:";
        }
    }

    if ($mode == "delete") {
        sqlStatement("DELETE FROM codes WHERE id = ?", [$code_id]);
        $code_id = 0;
    } elseif ($mode == "add" || $mode == "modify_complete") { // this covers both adding and modifying
        // A stored "I10." and a submitted "I10" are the same ICD-10 code, so a new
        // entry, or an edit that changes the code, type or modifier, checks both forms.
        // An unchanged edit checks only exact duplicates, so either entry of a pair
        // the upgrade kept stays editable.
        $stored = $code_id === '' ? null : QueryUtils::querySingleRow('SELECT `code`, `code_type`, `modifier` FROM `codes` WHERE `id` = ?', [$code_id]);
        $unchanged = is_array($stored) && $stored['code'] === $code && $stored['modifier'] === $modifier
            && is_numeric($stored['code_type']) && is_numeric($code_type) && $stored['code_type'] == $code_type;
        $dup_codes = ($is_icd10 && is_string($code) && !$unchanged) ? Icd10DxCodeForms::matchValues($code) : [$code];
        $dup_code_sql = implode(', ', array_map(fn($value): string => sprintf("'%s'", ffescape($value)), $dup_codes));
        $crow = sqlQuery("SELECT COUNT(*) AS count FROM codes WHERE " .
            "code_type = '" . ffescape($code_type) . "' AND " .
            "code IN (" . $dup_code_sql . ") AND " .
            "modifier = '" . ffescape($modifier) . "' AND " .
            "id != '" . add_escape_custom($code_id) . "'");
        if ($crow['count']) {
            $alertmsg = xl('Cannot add/update this entry because a duplicate already exists!');
        } else {
            $sql =
                "code = '" . ffescape($code) . "', " .
                "code_type = '" . ffescape($code_type) . "', " .
                "code_text = '" . ffescape($code_text) . "', " .
                "modifier = '" . ffescape($modifier) . "', " .
                "superbill = '" . ffescape($superbill) . "', " .
                "related_code = '" . ffescape($related_code) . "', " .
                "cyp_factor = '" . ffescape($cyp_factor) . "', " .
                "taxrates = '" . ffescape($taxrates) . "', " .
                "active = " . add_escape_custom($active) . ", " .
                "financial_reporting = " . add_escape_custom($financial_reporting) . ", " .
                "revenue_code = '" . ffescape($revenue_code) . "', " .
                "reportable = '" . add_escape_custom($reportable) . "' ";
            if ($code_id) {
                $query = "UPDATE codes SET $sql WHERE id = ?";
                sqlStatement($query, [$code_id]);
                sqlStatement("DELETE FROM prices WHERE pr_id = ? AND " .
                    "pr_selector = ''", [$code_id]);
            } else {
                $code_id = sqlInsert("INSERT INTO codes SET $sql");
            }

            if (!$alertmsg) {
                foreach ($_POST['fee'] as $key => $value) {
                    $value ??= 0;
                    if ($value) {
                        sqlStatement("INSERT INTO prices ( " .
                            "pr_id, pr_selector, pr_level, pr_price ) VALUES ( " .
                            "?, '', ?, ?)", [$code_id, $key, $value]);
                    }
                }
                $code = "";
                $code_type = "";
                $code_text = "";
                $modifier = "";
                $superbill = "";
                $code_id = 0;
                $related_code = '';
                $cyp_factor = 0;
                $taxrates = '';
                $active = 1;
                $reportable = 0;
                $revenue_code = '';
            }
        }
    } elseif ($mode == "edit") { // someone clicked [Edit]
        $sql = "SELECT * FROM codes WHERE id = ?";
        $results = sqlStatement($sql, [$code_id]);
        while ($row = sqlFetchArray($results)) {
            $code = $row['code'];
            $code_text = $row['code_text'];
            $code_type = $row['code_type'];
            $modifier = $row['modifier'];
            // $units        = $row['units'];
            $superbill = $row['superbill'];
            $related_code = $row['related_code'];
            $revenue_code = $row['revenue_code'] ?? '';
            $cyp_factor = $row['cyp_factor'];
            $taxrates = $row['taxrates'];
            $active = 0 + $row['active'];
            $reportable = 0 + $row['reportable'];
            $financial_reporting = 0 + $row['financial_reporting'];
        }
    } elseif ($mode == "modify") { // someone clicked [Modify]
        // this is to modify external code types, of which the modifications
        // are stored in the codes table
        $code_type_name_external = $_POST['code_type_name_external'];
        $code_external = $_POST['code_external'];
        $code_id = $_POST['code_id'];
        $results = return_code_information($code_type_name_external, $code_external, false); // only will return one item
        while ($row = sqlFetchArray($results)) {
            $code = $row['code'];
            $code_text = $row['code_text'];
            $code_type = $code_types[$code_type_name_external]['id'];
            $modifier = $row['modifier'];
            // $units        = $row['units'];
            $superbill = $row['superbill'];
            $related_code = $row['related_code'];
            $revenue_code = $row['revenue_code'] ?? '';
            $cyp_factor = $row['cyp_factor'];
            $taxrates = $row['taxrates'];
            $active = $row['active'];
            $reportable = $row['reportable'];
            $financial_reporting = $row['financial_reporting'];
        }
    }

    // If codes history is enabled in the billing globals save data to codes history table
    if (
        OEGlobalsBag::getInstance()->getBoolean('save_codes_history') && $alertmsg == '' &&
        (in_array($mode, ["add", "modify_complete", "delete"]))
    ) {
        $action_type = empty($_POST['code_id']) ? 'new' : $mode;
        $action_type = ($action_type == 'add') ? 'update' : $action_type;
        // A deletion records the code as it was stored; a save records what it saved.
        $code = $mode == "delete" ? $_POST['code'] : $saved_code;
        $code_type = $_POST['code_type'];
        $code_text = $_POST['code_text'];
        $modifier = $_POST['modifier'];
        $superbill = $_POST['form_superbill'];
        $related_code = $_POST['related_code'];
        $revenue_code = $_POST['revenue_code'] ?? '';
        $cyp_factor = $_POST['cyp_factor'] ?? 0;
        $active = empty($_POST['active']) ? 0 : 1;
        $reportable = empty($_POST['reportable']) ? 0 : 1; // dx reporting
        $financial_reporting = empty($_POST['financial_reporting']) ? 0 : 1; // financial service reporting
        $fee = json_encode($_POST['fee']);
        $code_sql = sqlFetchArray(sqlStatement("SELECT (ct_label) FROM code_types WHERE ct_id=?", [$code_type]));
        $code_name = '';

        if ($code_sql) {
            $code_name = $code_sql['ct_label'];
        }

        $category_id = $_POST['form_superbill'];
        $category_sql = sqlFetchArray(sqlStatement("SELECT (title) FROM list_options WHERE list_id='superbill'" .
            " AND option_id=?", [$category_id]));

        $category_name = '';

        if ($category_sql) {
            $category_name = $category_sql['title'];
        }

        $date = date('Y-m-d H:i:s');
        $date = oeFormatShortDate($date);
        $results = sqlStatement(
            "INSERT INTO codes_history ( " .
            "date, code, modifier, active,diagnosis_reporting,financial_reporting,category,code_type_name," .
            "code_text,code_text_short,prices,action_type, update_by ) VALUES ( " .
            "?, ?,? ,? ,? ,? ,? ,? ,? ,? ,? ,? ,?)",
            [$date, $code, $modifier, $active, $reportable, $financial_reporting, $category_name, $code_name, $code_text, '', $fee, $action_type, $session->get('authUser')]
        );
    }
}

$related_desc = '';
if (!empty($related_code)) {
    $related_desc = $related_code;
}

$fstart = ($_REQUEST['fstart'] ?? null) + 0;
if (isset($_REQUEST['filter'])) {
    $filter = [];
    $filter_key = [];
    foreach ($_REQUEST['filter'] as $var) {
        $var += 0;
        $filter[] = $var;
        $var_key = convert_type_id_to_key($var);
        $filter_key[] = $var_key;
    }
}

$search = $_REQUEST['search'] ?? null;
$search_reportable = $_REQUEST['search_reportable'] ?? null;
$search_financial_reporting = $_REQUEST['search_financial_reporting'] ?? null;

$search_active = $_REQUEST['search_active'] ?? null;

// Build the filter_elements array
$filter_elements = [];
if (!empty($search_reportable)) {
    $filter_elements['reportable'] = $search_reportable;
}

if (!empty($search_financial_reporting)) {
    $filter_elements['financial_reporting'] = $search_financial_reporting;
}

if (!empty($search_active)) {
    $filter_elements['active'] = $search_active;
}

if (isset($_REQUEST['filter'])) {
    $count = main_code_set_search($filter_key, $search, null, null, false, null, true, null, null, $filter_elements);
}

if ($fstart >= ($count ?? null)) {
    $fstart -= $pagesize;
}

if ($fstart < 0) {
    $fstart = 0;
}

$fend = $fstart + $pagesize;
if ($fend > ($count ?? null)) {
    $fend = $count ?? null;
}
?>

<html>
<head>
    <title><?php echo xlt("Codes"); ?></title>

    <?php Header::setupHeader(['jquery-ui', 'jquery-ui-base']); ?>

    <style>
        .ui-autocomplete {
            max-height: 350px;
            max-width: 35%;
            overflow-y: auto;
            overflow-x: hidden;
        }

        #rotate-text {
            width: 25px;
            transform: rotate(-90deg);
            align-content: center;
        }

        .table thead th {
            position: sticky; /* Makes the header sticky */
            top: 0; /* Keeps the header at the top of the table container */
            z-index: 2; /* Ensures the header stays above table body rows */
            background-color: #f8f9fa; /* Matches Bootstrap's default header background */
            border-bottom: 2px solid #dee2e6; /* Retain the default border style */
        }
    </style>
    <script>
        <?php if ($institutional) { ?>
        $(function () {
            var cache = {};
            $(".revcode").autocomplete({
                minLength: 1,
                source: function (request, response) {
                    var term = request.term;
                    request.code_group = "revenue_code";
                    if (term in cache) {
                        response(cache[term]);
                        return;
                    }
                    $.getJSON("<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/interface/billing/ub04_helpers.php", request, function (data, status, xhr) {
                        cache[term] = data;
                        response(data);
                    });
                }
            }).dblclick(function (event) {
                $(this).autocomplete('search', " ");
            });
        });
        <?php } ?>

        // This is for callback by the find-code popup.
        // Appends to or erases the current list of related codes.
        function set_related(codetype, code, selector, codedesc) {
            var f = document.forms[0];
            var s = f.related_code.value;
            if (code) {
                if (s.length > 0) s += ';';
                s += codetype + ':' + code;
            } else {
                s = '';
            }
            f.related_code.value = s;
            f.related_desc.value = s;
        }

        // This is for callback by the find-code popup.
        // Returns the array of currently selected codes with each element in codetype:code format.
        function get_related() {
            return document.forms[0].related_code.value.split(';');
        }

        // This is for callback by the find-code popup.
        // Deletes the specified codetype:code from the currently selected list.
        function del_related(s) {
            my_del_related(s, document.forms[0].related_code, false);
            my_del_related(s, document.forms[0].related_desc, false);
        }

        // This invokes the find-code popup.
        function sel_related() {
            var f = document.forms[0];
            var i = f.code_type.selectedIndex;
            var codetype = '';
            if (i >= 0) {
                var myid = f.code_type.options[i].value;
                <?php
                foreach ($code_types as $key => $value) {
                    $codeid = $value['id'];
                    $coderel = $value['rel'];
                    if (!$coderel) {
                        continue;
                    }

                    echo "  if (myid == $codeid) codetype = '$coderel';";
                }
                ?>
            }
            if (!codetype) {
                alert(<?php echo xlj('This code type does not accept relations.'); ?>);
                return;
            }
            dlgopen('find_code_dynamic.php', '_blank', 900, 600);
        }

        // Some validation for saving a new code entry.
        function validEntry(f) {
            if (!f.code.value) {
                alert(<?php echo xlj('No code was specified!'); ?>);
                return false;
            }
            <?php if (OEGlobalsBag::getInstance()->get('ippf_specific')) { ?>
            if (f.code_type.value == 12 && !f.related_code.value) {
                alert(<?php echo xlj('A related IPPF code is required!'); ?>);
                return false;
            }
            <?php } ?>
            return true;
        }

        function submitAdd() {
            var f = document.forms[0];
            if (!validEntry(f)) return;
            f.mode.value = 'add';
            f.code_id.value = '';
            f.submit();
        }

        function submitUpdate() {
            var f = document.forms[0];
            if (!parseInt(f.code_id.value)) {
                alert(<?php echo xlj('Cannot update because you are not editing an existing entry!'); ?>);
                return;
            }
            if (!validEntry(f)) return;
            f.mode.value = 'add';
            f.submit();
        }

        function submitModifyComplete() {
            var f = document.forms[0];
            f.mode.value = 'modify_complete';
            f.submit();
        }

        function submitEdit(id) {
            var f = document.forms[0];
            f.mode.value = 'edit';
            f.code_id.value = id;
            f.submit();
        }

        function submitModify(code_type_name, code, id) {
            var f = document.forms[0];
            f.mode.value = 'modify';
            f.code_external.value = code;
            f.code_id.value = id;
            f.code_type_name_external.value = code_type_name;
            f.submit();
        }


        function submitDelete(id) {
            var f = document.forms[0];
            f.mode.value = 'delete';
            f.code_id.value = id;
            f.submit();
        }

        function getCTMask() {
            var ctid = document.forms[0].code_type.value;
            <?php
            foreach ($code_types as $key => $value) {
                $ctid = $value['id'];
                $ctmask = $value['mask'];
                echo " if (ctid == " . js_escape($ctid) . ") return " . js_escape($ctmask) . ";\n";
            }
            ?>
            return '';
        }

    </script>

</head>
<body class="body_top">

<form method='post' action='superbill_custom_full.php' name='theform'>
    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>"/>

    <input type='hidden' name='mode' value=''/>

    <br/>

    <div class="container">
        <p><?php echo xlt('Not all fields are required for all codes or code types.'); ?></p>
        <div class="form-group row">
            <label for="code_type" class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Type'); ?>:</label>
            <div class="col-md">
                <?php if ($mode != "modify") { ?>
                <select name="code_type" id="code_type" class='form-control form-control-sm'>
                    <?php } ?>

                    <?php $external_sets = []; ?>
                    <?php foreach ($code_types as $key => $value) { ?>
                        <?php if (!($value['external'])) { ?>
                            <?php if ($mode != "modify") { ?>
                                <option
                                    value="<?php echo attr($value['id']) ?>"
                                    <?php if (!empty($code_type) && ($code_type == $value['id'])) {
                                        echo " selected";
                                    } ?>><?php echo xlt($value['label']) ?></option>
                            <?php } ?>
                        <?php } ?>
                        <?php if ($value['external']) {
                            $external_sets[] = $key;
                        } ?>
                    <?php } // end foreach ?>

                    <?php if ($mode != "modify") { ?>
                </select>
            <?php } ?>
                <?php if ($mode == "modify") { ?>
                    <input type='text' class='form-control form-control-sm' size='4' name='code_type'
                           readonly='readonly' style='display:none' value='<?php echo attr($code_type) ?>'/>
                    <?php echo text($code_type_name_external); ?>
                <?php } ?>
            </div>
            <label class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Code'); ?>:</label>
            <div class="col-md">
                <?php if ($mode == "modify") { ?>
                    <input type='text' class='form-control form-control-sm' size='6' name='code' readonly='readonly'
                           value='<?php echo attr($code) ?>'/>
                <?php } else { ?>
                    <input type='text' class='form-control form-control-sm' size='6' name='code'
                           value='<?php echo attr($code ?? '') ?>' onkeyup='maskkeyup(this,getCTMask())'
                           onblur='maskblur(this,getCTMask())'/>
                <?php } ?>
            </div>
            <?php if (modifiers_are_used()) { ?>
            <label for="modifier" class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Modifier'); ?>
                :</label>
            <div class="col-md">
                <?php if ($mode == "modify") { ?>
                    <input type='text' size='6' class='form-control form-control-sm' name='modifier' readonly='readonly'
                           value='<?php echo attr($modifier) ?>'/>
                <?php } else { ?>
                    <input type='text' size='6' class='form-control form-control-sm' name='modifier'
                           value='<?php echo attr($modifier ?? '') ?>'/>
                <?php } ?>
                <?php } else { ?>
                    <input type='hidden' name='modifier' value=''/>
                <?php } ?>
            </div>
            <div class="col-md">
                <input type='checkbox' name='active'
                       value='1'<?php if (!empty($active) || ($mode == 'modify' && $active == null)) {
                            echo ' checked';
                                } ?> />
                <?php echo xlt('Active'); ?>
            </div>
        </div>
        <div class="form-group row">
            <label for="code_text" class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Description'); ?>
                :</label>
            <div class="col-md">
                <?php if ($mode == "modify") { ?>
                    <input type='text' size='50' class='form-control form-control-sm' name="code_text"
                           readonly="readonly" value='<?php echo attr($code_text ?? '') ?>'/>
                <?php } else { ?>
                    <input type='text' size='50' class='form-control form-control-sm' name="code_text"
                           value='<?php echo attr($code_text ?? '') ?>'/>
                <?php } ?>
            </div>
            <?php if ($institutional) { ?>
                <label for="revenue_code"
                       class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Revenue Code'); ?>:</label>
                <div class="col-md">
                    <?php if ($mode == "modify") { ?>
                        <input type='text' size='6' class='form-control form-control-sm' name="revenue_code"
                               readonly="readonly" value='<?php echo attr($revenue_code) ?>'/>
                    <?php } else { ?>
                        <input type='text' size='6' class='form-control form-control-sm revcode' name="revenue_code"
                               title='<?php echo xla('Type to search and select revenue code'); ?>'
                               value='<?php echo attr($revenue_code) ?>'>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
        <div class="form-group row">
            <label for="superbill" class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Category'); ?>
                :</label>
            <div class="col-md">
                <?php generate_form_field(['data_type' => 1, 'field_id' => 'superbill', 'list_id' => 'superbill', 'smallform' => 'true'], ($superbill ?? '')); ?>
            </div>
            <div class="col-md">
                <input type='checkbox' title='<?php echo xla("Syndromic Surveillance Report") ?>' name='reportable'
                       value='1'<?php if (!empty($reportable)) {
                            echo ' checked';
                                } ?> />
                <?php echo xlt('Diagnosis Reporting'); ?>
            </div>
            <div class="col-md">
                <input type='checkbox' title='<?php echo xla("Service Code Finance Reporting") ?>'
                       name='financial_reporting' value='1'<?php if (!empty($financial_reporting)) {
                            echo ' checked';
                                                           } ?> />
                <?php echo xlt('Service Reporting'); ?>
            </div>
        </div>
        <div class="form-group row">
            <label class="col-form-label col-form-label-sm col-md-1 <?php if (empty(OEGlobalsBag::getInstance()->get('ippf_specific'))) {
                echo 'd-none';
                                                                    } ?>"><?php echo xlt('CYP Factor'); ?>:</label>
            <div class="col-md <?php if (empty(OEGlobalsBag::getInstance()->get('ippf_specific'))) {
                echo 'd-none';
                               } ?>">
                <input type='text' class='form-control form-control-sm' size='10' maxlength='20' name="cyp_factor"
                       value='<?php echo attr($cyp_factor ?? '') ?>'/>
            </div>
            <label class="col-form-label col-form-label-sm col-md-1 <?php if (!related_codes_are_used()) {
                echo "d-none";
                                                                    } ?>"><?php echo xlt('Relate To'); ?>:</label>
            <div class="col-md <?php if (!related_codes_are_used()) {
                echo "d-none";
                               } ?>">
                <input type='text' class='form-control form-control-sm' size='50' name='related_desc'
                       value='<?php echo attr($related_desc) ?>' onclick="sel_related()"
                       title='<?php echo xla('Click to select related code'); ?>' readonly/>
                <input type='hidden' name='related_code' value='<?php echo attr($related_code) ?>'/>
            </div>
            <label class="col-form-label col-form-label-sm col-md-1"><?php echo xlt('Fees'); ?>:</label>
            <?php
            $pres = sqlStatement("SELECT lo.option_id, lo.title, p.pr_price " .
                "FROM list_options AS lo LEFT OUTER JOIN prices AS p ON " .
                "p.pr_id = ? AND p.pr_selector = '' AND p.pr_level = lo.option_id " .
                "WHERE lo.list_id = 'pricelevel' AND lo.activity = 1 ORDER BY lo.seq, lo.title", [$code_id]);
            for ($i = 0; $prow = sqlFetchArray($pres); ++$i) {
                echo "<label class='col-form-label col-form-label-sm'>" . text(xl_list_label($prow['title'])) . "</label>";
                echo "<div class='col-md'><input type='text' class='form-control form-control-sm' size='6' name='fee[" . attr($prow['option_id']) . "]' " .
                    "value='" . attr($prow['pr_price']) . "' /></div>\n";
            }
            ?>
            <?php
            $taxline = '';
            $pres = sqlStatement("SELECT option_id, title FROM list_options " .
                "WHERE list_id = 'taxrate' AND activity = 1 ORDER BY seq");
            while ($prow = sqlFetchArray($pres)) {
                $taxline .= "<input type='checkbox' name='taxrate[" . attr($prow['option_id']) . "]' value='1'";
                if (str_contains(":$taxrates", (string) $prow['option_id'])) {
                    $taxline .= " checked";
                }

                $taxline .= " />\n";
                $taxline .= text(xl_list_label($prow['title'])) . "\n";
            }

            if ($taxline) { ?>
                <div class="col-md"><?php echo xlt('Taxes'); ?>: <?php echo $taxline; ?></div>
            <?php } ?>
        </div>
        <input type="hidden" name="code_id" value="<?php echo attr($code_id) ?>"/>
        <input type="hidden" name="code_type_name_external" value="<?php echo attr($code_type_name_external ?? '') ?>"/>
        <input type="hidden" name="code_external" value="<?php echo attr($code_external ?? '') ?>"/>
        <?php if ($thisauthwrite) { ?>
            <p class="text-center">
                <?php if ($mode == "modify") { ?>
                    <a href='javascript:submitModifyComplete();' class='link'>[<?php echo xlt('Update'); ?>]</a>
                <?php } else { ?>
                    <a href='javascript:submitUpdate();' class='link'>[<?php echo xlt('Update'); ?>]</a>
                    &nbsp;&nbsp;
                    <a href='javascript:submitAdd();' class='link'>[<?php echo xlt('Add as New'); ?>]</a>
                <?php } ?>
            </p>
        <?php } ?>
    </div>
    <div class="container-fluid">
        <div class="row align-items-end">
            <div class="col-md-2">
                <select name='filter[]' class="form-control form-control-sm" multiple='multiple'>
                    <?php
                    foreach ($code_types as $value) {
                        echo "<option value='" . attr($value['id']) . "'";
                        if (isset($filter) && in_array($value['id'], $filter)) {
                            echo " selected";
                        }

                        echo ">" . xlt($value['label']) . "</option>\n";
                    }
                    ?>
                </select>
            </div>
            <div class="col-md">
                <input type="text" name="search" class="form-control form-control-sm" size="5"
                       value="<?php echo attr($search) ?>"/>
            </div>
            <div class="col-md">
                <input type="submit" class="btn btn-primary btn-sm" name="go" value='<?php echo xla('Search'); ?>'/>
            </div>
            <div class="col-md">
                <input type='checkbox' title='<?php echo xla("Only Show Diagnosis Reporting Codes") ?>'
                       name='search_reportable' value='1'<?php if (!empty($search_reportable)) {
                            echo ' checked';
                                                         } ?> /><?php echo xlt('Diagnosis Reporting Only'); ?>
            </div>
            <div class="col-md">
                <input type='checkbox' title='<?php echo xla("Only Show Service Code Finance Reporting Codes") ?>'
                       name='search_financial_reporting' value='1'<?php if (!empty($search_financial_reporting)) {
                            echo ' checked';
                                                                  } ?> /><?php echo xlt('Service Reporting Only'); ?>
                <input type='hidden' name='fstart' value='<?php echo attr($fstart) ?>'/>
            </div>
            <div class="col-md">
                <input type='checkbox' title='<?php echo xla("Only Show Active Codes ") ?>' name='search_active'
                       value='1'<?php if (!empty($search_active)) {
                            echo ' checked';
                                } ?> /><?php echo xlt('Active Codes'); ?>
            </div>
            <div class="col-md text-right"><?php
                $paginator = new PaginationUtils();
                echo $paginator->render(
                    offset: $fstart,
                    pageSize: $pagesize,
                    totalCount: $count ?? 0,
                    filename: basename(__FILE__),
                    excludeParams: ['mode']
                );
                ?></div>
        </div>
    </div>
</form>

<table class='table table-striped table-bordered'>
    <thead>
    <tr style="height: 80px">
        <th><span class='font-weight-bold'><?php echo xlt('Code'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Mod'); ?></span></th>
        <?php if ($institutional) { ?>
            <th><span class='font-weight-bold'><?php echo xlt('Revenue'); ?></span></th>
        <?php } ?>
        <th><span class='font-weight-bold'><?php echo xlt('Act'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Category'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Dx Rep'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Serv Rep'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Type'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Description'); ?></span></th>
        <th><span class='font-weight-bold'><?php echo xlt('Short Description'); ?></span></th>
        <?php if (related_codes_are_used()) { ?>
            <th><span class='font-weight-bold'><?php echo xlt('Related'); ?></span></th>
        <?php } ?>
        <?php
        $pres = sqlStatement("SELECT title FROM list_options " .
            "WHERE list_id = 'pricelevel' AND activity = 1 ORDER BY seq, title");
        while ($prow = sqlFetchArray($pres)) {
            echo "  <th class='font-weight-bold text-right text-wrap' id='rotate-text''>" . text(xl_list_label($prow['title'])) . "</td>\n";
        }
        ?>
        <th></th>
        <th></th>
    </tr>
    </thead>
    <?php

    if (isset($_REQUEST['filter'])) {
        $res = main_code_set_search($filter_key, $search, null, null, false, null, false, $fstart, ($fend - $fstart), $filter_elements);
    }

    for ($i = 0; $row = sqlFetchArray($res); $i++) {
        $all[$i] = $row;
    }

    if (!empty($all)) {
        $count = 0;
        foreach ($all as $iter) {
            $count++;

            $has_fees = false;
            foreach ($code_types as $value) {
                if ($value['id'] == $iter['code_type']) {
                    $has_fees = $value['fee'];
                    break;
                }
            }

            echo " <tr>\n";
            echo "  <td class='text'>" . text($iter["code"]) . "</td>\n";
            echo "  <td class='text'>" . text($iter["modifier"]) . "</td>\n";
            if ($institutional) {
                echo "  <td class='text'>" . ($iter['revenue_code'] > '' ? text($iter['revenue_code']) : 'none') . "</td>\n";
            }
            if ($iter["code_external"] > 0) {
                // If there is no entry in codes sql table, then default to active
                //  (this is reason for including NULL below)
                echo "  <td class='text'>" . (($iter["active"] || $iter["active"] == null) ? xlt('Yes') : xlt('No')) . "</td>\n";
            } else {
                echo "  <td class='text'>" . (($iter["active"]) ? xlt('Yes') : xlt('No')) . "</td>\n";
            }

            $sres = sqlStatement("SELECT title " .
                "FROM list_options AS lo " .
                "WHERE lo.list_id = 'superbill' AND lo.option_id = ?", [$iter['superbill']]);
            if ($srow = sqlFetchArray($sres)) {
                echo "  <td class='text'>" . text($srow['title']) . "</td>\n";
            } else {
                echo "  <td class='text'>" . '' . "</td>\n";
            }
            echo "  <td class='text'>" . ($iter["reportable"] ? xlt('Yes') : xlt('No')) . "</td>\n";
            echo "  <td class='text'>" . ($iter["financial_reporting"] ? xlt('Yes') : xlt('No')) . "</td>\n";
            echo "  <td class='text'>" . text($iter['code_type_name']) . "</td>\n";
            echo "  <td class='text'>" . text($iter['code_text']) . "</td>\n";
            echo "  <td class='text'>" . text($iter['code_text_short']) . "</td>\n";

            if (related_codes_are_used() && $iter['related_code']) {
                // Show related codes.
                echo "  <td class='text'>";
                $arel = explode(';', (string) $iter['related_code']);
                foreach ($arel as $tmp) {
                    [$reltype, $relcode] = explode(':', $tmp);
                    $code_description = lookup_code_descriptions($reltype . ":" . $relcode);
                    echo text($relcode) . ' ' . text(trim($code_description)) . '<br />';
                }

                echo "</td>\n";
            } else {
                echo "  <td class='text'>" . '' . "</td>\n";
            }

            $pres = sqlStatement("SELECT p.pr_price " .
                "FROM list_options AS lo LEFT OUTER JOIN prices AS p ON " .
                "p.pr_id = ? AND p.pr_selector = '' AND p.pr_level = lo.option_id " .
                "WHERE lo.list_id = 'pricelevel' AND lo.activity = 1 ORDER BY lo.seq", [$iter['id']]);
            while ($prow = sqlFetchArray($pres)) {
                echo "<td class='text text-right'>" . text(FormatMoney::getBucks($prow['pr_price'])) . "</td>\n";
            }

            if ($thisauthwrite) {
                if ($iter["code_external"] > 0) {
                    echo "  <td class='text-right'><a class='link' href='javascript:submitModify(" . attr_js($iter['code_type_name']) . "," . attr_js($iter['code']) . "," . attr_js($iter['id']) . ")'>[" . xlt('Modify') . "]</a></td>\n";
                } else {
                    echo "  <td class='text-right'><a class='link' href='javascript:submitDelete(" . attr_js($iter['id']) . ")'>[" . xlt('Delete') . "]</a></td>\n";
                    echo "  <td class='text-right'><a class='link' href='javascript:submitEdit(" . attr_js($iter['id']) . ")'>[" . xlt('Edit') . "]</a></td>\n";
                }
            }

            echo " </tr>\n";
        }
    }

    ?>

</table>

<script>
    <?php
    if ($alertmsg) {
        echo "alert(" . js_escape($alertmsg) . ");\n";
    }
    ?>
</script>

</body>
</html>
