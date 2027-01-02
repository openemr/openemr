<?php

/**
 * LBF form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2009-2022 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Billing\FeeSheet;
use OpenEMR\Billing\FeeSheetBillingLine;
use OpenEMR\Billing\FeeSheetHtml;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\LayoutColumnUpdate;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\CoreFormToPortalUtility;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Layouts\LayoutsUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\EmployerService;
use OpenEMR\Services\FormService;
use OpenEMR\Validators\LbfValidation;

// block of code to securely support use by the patient portal
// Need access to classes, so run autoloader now instead of in globals.php.
require_once __DIR__ . "/../../../vendor/autoload.php";
$patientPortalSession = CoreFormToPortalUtility::isPatientPortalSession(CurrentRequest::get()->query);
if ($patientPortalSession) {
    $session = SessionWrapperFactory::getInstance()->getPortalSession();
    $ignoreAuth_onsite_portal = true;
} else {
    $session = SessionWrapperFactory::getInstance()->getCoreSession();
}

require_once "../../globals.php";
require_once "$srcdir/options.inc.php";
require_once "$srcdir/FeeSheetHtml.class.php";

/**
 * @var string $srcdir
 * @var string $rootdir
 * @var int $pid
 * @var int $encounter
 * @var int $userauthorized
 * @var string $BS_COL_CLASS
 */


$code_types = CodeTypeRegistry::codeTypes();

$CPR = 4; // cells per row

$pprow = [];

$alertmsg = '';
$postedNewFormValues = [];
$postedChartValues = [];
// Submitted text of refused fields, shown again for correction. Never saved.
$redisplayOnlyValues = [];

/**
 * After a refused clinical field, show the fee sheet lines that were posted
 * instead of the stored rows, so the next save still sends them.
 */
$lbfRestorePostedFeeSheet = static function (FeeSheet $fs, mixed $postedBill, mixed $postedProd): void {
    $fs->serviceitems = [];
    if (is_array($postedBill)) {
        foreach ($postedBill as $postedLine) {
            if (!is_array($postedLine) || !isset($postedLine['code_type'], $postedLine['code'])) {
                continue;
            }
            // A deleted line that was never stored has nothing to show or delete again.
            $lineId = is_numeric($postedLine['id'] ?? null) ? (int) $postedLine['id'] : 0;
            if (($postedLine['del'] ?? null) && $lineId <= 0) {
                continue;
            }
            $existing = (new FeeSheetBillingLine())->editable($lineId, $fs->pid, $fs->encounter);
            $postedPrice = $postedLine['price'] ?? null;
            // The posted price is for one unit, and a stored service posts no units. The line takes
            // a total and rounds it to cents, so use every unit or the next save changes the fee.
            $lineUnits = $postedLine['units'] ?? $existing['units'] ?? 1;
            $lineUnits = is_numeric($lineUnits) && (int) $lineUnits !== 0 ? (int) $lineUnits : 1;
            $fs->addServiceLineItem([
                'id' => $postedLine['id'] ?? 0,
                'codetype' => is_scalar($postedLine['code_type']) ? (string) $postedLine['code_type'] : '',
                'code' => is_scalar($postedLine['code']) ? trim((string) $postedLine['code']) : '',
                'revenue_code' => $postedLine['revenue_code'] ?? $existing['revenue_code'] ?? '',
                'modifier' => isset($postedLine['mod']) && is_scalar($postedLine['mod']) ? trim((string) $postedLine['mod']) : '',
                'units' => $lineUnits,
                'fee' => (is_numeric($postedPrice) ? (0 + $postedPrice) : 0) * $lineUnits,
                'pricelevel' => $postedLine['pricelevel'] ?? '',
                'billed' => $postedLine['billed'] ?? null,
                'provider_id' => $postedLine['provid'] ?? 0,
                'del' => $postedLine['del'] ?? null,
            ]);
        }
    }
    $fs->productitems = [];
    if (is_array($postedProd)) {
        foreach ($postedProd as $postedLine) {
            if (!is_array($postedLine) || !isset($postedLine['drug_id'])) {
                continue;
            }
            if (($postedLine['del'] ?? null) && !(int) (is_numeric($postedLine['sale_id'] ?? null) ? $postedLine['sale_id'] : 0)) {
                continue;
            }
            $postedPrice = $postedLine['price'] ?? null;
            $postedUnits = isset($postedLine['units']) && is_numeric($postedLine['units']) ? (int) $postedLine['units'] : 1;
            $effectiveUnits = $postedUnits === 0 ? 1 : $postedUnits;
            $fs->addProductLineItem([
                'drug_id' => is_scalar($postedLine['drug_id']) ? $postedLine['drug_id'] : 0,
                'selector' => $postedLine['selector'] ?? '',
                'sale_id' => $postedLine['sale_id'] ?? 0,
                'units' => $effectiveUnits,
                'fee' => (is_numeric($postedPrice) ? (0 + $postedPrice) : 0) * $effectiveUnits,
                'pricelevel' => $postedLine['pricelevel'] ?? '',
                'billed' => $postedLine['billed'] ?? null,
                'warehouse_id' => $postedLine['warehouse'] ?? '',
                'del' => $postedLine['del'] ?? null,
            ], false);
        }
    }
};

function lbf_new_end_cell(): void
{
    global $item_count, $historical_ids, $USING_BOOTSTRAP;
    if ($item_count > 0) {
        echo $USING_BOOTSTRAP ? "</div>" : "</td>";
        foreach ($historical_ids as $key => $dummy) {
            // If $USING_BOOTSTRAP this won't happen.
            $historical_ids[$key] .= "</td>";
        }
        $item_count = 0;
    }
}

function lbf_new_end_row(): void
{
    global $cell_count, $CPR, $historical_ids, $USING_BOOTSTRAP, $BS_COL_CLASS;
    lbf_new_end_cell();
    if ($USING_BOOTSTRAP) {
        if ($cell_count > 0 && $cell_count < $CPR) {
            // Create a cell occupying the remaining bootstrap columns.
            // BS columns will be less than 12 if $CPR is not 2, 3, 4, 6 or 12.
            $bs_cols_remaining = ($CPR - $cell_count) * intval(12 / $CPR);
            echo "<div class='$BS_COL_CLASS-$bs_cols_remaining'></div>";
        }
        if ($cell_count > 0) {
            echo "</div><!-- End BS row -->\n";
        }
    } else {
        if ($cell_count > 0) {
            for (; $cell_count < $CPR; ++$cell_count) {
                echo "<td class='border-top-0'></td>";
                foreach ($historical_ids as $key => $dummy) {
                    $historical_ids[$key] .= "<td class='border-top-0'></td>";
                }
            }
            foreach ($historical_ids as $key => $dummy) {
                echo $historical_ids[$key];
            }
            echo "</tr>\n";
        }
    }
    $cell_count = 0;
}

// $is_lbf is defined in trend_form.php and indicates that we are being
// invoked from there; in that case the current encounter is irrelevant.
$from_trend_form = !empty($is_lbf);
// Yet another invocation from somewhere other than encounter.
// don't show any action buttons.
$from_lbf_edit = CurrentRequest::get()->query->has('isShow') ? 1 : 0;
$patient_portal = $ignoreAuth_onsite_portal ? 1 : 0;
$from_lbf_edit = $patient_portal ? 1 : $from_lbf_edit;
// This is true if the page is loaded into an iframe in add_edit_issue.php.
$from_issue_form = !empty($_REQUEST['from_issue_form']);

$formname = InputString::of(CurrentRequest::get()->query, 'formname') ?? '';
$formid = EncounterFormAccess::requireRequestId(CurrentRequest::get()->query, 'id', $formname);
// know LBF origin
$form_origin = CurrentRequest::get()->query->has('formOrigin') ? (int)InputString::of(CurrentRequest::get()->query, 'formOrigin') : null;
$is_portal_module = $form_origin === 2;
$is_portal_dashboard = $form_origin === 1; // 0 is portal
// can be used to assign to existing encounter
$portal_form_pid = 0;
if ($form_origin !== null) {
    $portal_form_pid = sqlQuery(
        "SELECT id, pid FROM `onsite_documents` WHERE `encounter` != 0 AND `encounter` = ?",
        [$formid]
    )['pid'] ?? 0;
}
$is_core = !($portal_form_pid || $patient_portal || $is_portal_dashboard || $is_portal_module);

if ($patientPortalSession && !empty($formid)) {
    $pidForm = sqlQuery("SELECT `pid` FROM `forms` WHERE `form_id` = ? AND `formdir` = ?", [$formid, $formname])['pid'];
    if (empty($pidForm) || ($pidForm != $session->get('pid'))) {
        echo xlt("illegal Action");
        SessionWrapperFactory::getInstance()->destroyPortalSession();
        exit;
    }
}

$visitid = (int)(InputString::isBlank(CurrentRequest::get()->query, 'visitid') ? $encounter : InputString::of(CurrentRequest::get()->query, 'visitid'));

if ($is_core) {
    EncounterFormAccess::assertFormBelongsToSessionPatient($formid, $formname);
}

// If necessary get the encounter from the forms table entry for this form.
if ($formid && !$visitid && $is_core) {
    $frow = sqlQuery(
        "SELECT pid, encounter FROM forms WHERE " .
        "form_id = ? AND formdir = ? AND deleted = 0",
        [$formid, $formname]
    );
    $visitid = (int)$frow['encounter'];
}

if (!$from_trend_form && !$visitid && !$from_lbf_edit && $is_core) {
    die("Internal error: we do not seem to be in an encounter!");
}

$grparr = [];
getLayoutProperties($formname, $grparr, '*');
$lobj = $grparr[''];
$formtitle = $lobj['grp_title'];
$formhistory = 0 + $lobj['grp_repeats'];
$grp_last_update = $lobj['grp_last_update'];

// When the layout specifies display of historical values of input fields,
// we abandon responsive design of the form and instead present it in a
// horizontally scrollable table. There seems no better way to show the
// history on small devices, and in this case the form will be designed for
// data entry on the left side anyway.
//
$USING_BOOTSTRAP = empty($formhistory);

if (!empty($lobj['grp_columns'])) {
    $CPR = (int)$lobj['grp_columns'];
}
if (!empty($lobj['grp_size'])) {
    $FONTSIZE = (int)$lobj['grp_size'];
}
if (!empty($lobj['grp_issue_type'])) {
    $LBF_ISSUE_TYPE = $lobj['grp_issue_type'];
}
if (!empty($lobj['grp_aco_spec'])) {
    $LBF_ACO = explode('|', (string) $lobj['grp_aco_spec']);
}
if ($lobj['grp_services']) {
    $LBF_SERVICES_SECTION = $lobj['grp_services'] == '*' ? '' : $lobj['grp_services'];
}
if ($lobj['grp_products']) {
    $LBF_PRODUCTS_SECTION = $lobj['grp_products'] == '*' ? '' : $lobj['grp_products'];
}
if ($lobj['grp_diags']) {
    $LBF_DIAGS_SECTION = $lobj['grp_diags'] == '*' ? '' : $lobj['grp_diags'];
}

$LBF_REFERRALS_SECTION = !empty($lobj['grp_referrals']);

$LBF_SECTION_DISPLAY_STYLE = $lobj['grp_init_open'] ? 'block' : 'none';

$LBF_ENABLE_SAVE_CLOSE = OEGlobalsBag::getInstance()->getBoolean('gbl_form_save_close');

// Check access control.
if (!AclMain::aclCheckCore('admin', 'super') && !empty($LBF_ACO)) {
    $auth_aco_write = AclMain::aclCheckCore($LBF_ACO[0], $LBF_ACO[1], '', 'write');
    $auth_aco_addonly = AclMain::aclCheckCore($LBF_ACO[0], $LBF_ACO[1], '', 'addonly');
    if (!$auth_aco_write && (!$auth_aco_addonly || $formid)) {
        AccessDeniedHelper::deny('Unauthorized access to LBF form');
    }
}

if (isset($LBF_SERVICES_SECTION) || isset($LBF_PRODUCTS_SECTION) || isset($LBF_DIAGS_SECTION)) {
    $fs = new FeeSheetHtml($pid, $visitid);
}

if (!$from_trend_form) {
    $fname = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/LBF/" . check_file_dir_name($formname) . ".plugin.php";
    if (file_exists($fname)) {
        include_once $fname;
    }
}

// If Save was clicked, save the info.
//
if (
    !empty($_POST['bn_save']) ||
    !empty($_POST['bn_save_print']) ||
    !empty($_POST['bn_save_continue']) ||
    !empty($_POST['bn_save_checkout']) ||
    !empty($_POST['bn_save_close'])
) {
    $columnRows = QueryUtils::fetchRecords(
        "SELECT field_id, source, data_type FROM layout_options "
        . "WHERE form_id = ? AND uor > 0 AND field_id != '' AND "
        . "edit_options != 'H' AND edit_options NOT LIKE '%0%' "
        . "ORDER BY group_id, seq",
        [$formname]
    );
    foreach ($columnRows as $checkRow) {
        $dataType = $checkRow['data_type'] ?? null;
        if ($dataType === 31 || $dataType === '31') {
            continue;
        }
        $checkId = $checkRow['field_id'] ?? null;
        if (!is_string($checkId)) {
            throw new \OpenEMR\Common\Database\SqlQueryException('', 'The layout column cannot be saved.');
        }
        $checkSource = $checkRow['source'] ?? null;
        if ($checkSource === 'D' && !str_starts_with($checkId, 'em_')) {
            LayoutColumnUpdate::patientStatement($checkId);
        } elseif ($checkSource === 'V') {
            LayoutColumnUpdate::encounterStatement($checkId);
        }
    }

    $newid = 0;
    $postedNewFormValues = [];
    $deferredNewFormWrites = [];
    $newEmployerData = [];
    $postedChartValues = [];
    // Submitted text of refused fields, shown again for correction. Never saved.
    $redisplayOnlyValues = [];

    $my_form_id = $formid ?: $newid;

    // If there is an issue ID, update it in the forms table entry.
    $postedHeaderIds = \OpenEMR\Common\Http\CurrentRequest::get()->request->all();
    if ($formid && array_key_exists('form_issue_id', $postedHeaderIds)) {
        sqlStatement(
            "UPDATE forms SET issue_id = ? WHERE formdir = ? AND form_id = ? AND deleted = 0",
            [$postedHeaderIds['form_issue_id'], $formname, $my_form_id]
        );
    }

    // If there is a provider ID, update it in the forms table entry.
    if ($formid && array_key_exists('form_provider_id', $postedHeaderIds)) {
        sqlStatement(
            "UPDATE forms SET provider_id = ? WHERE formdir = ? AND form_id = ? AND deleted = 0",
            [$postedHeaderIds['form_provider_id'], $formname, $my_form_id]
        );
    }

    $newhistorydata = [];
    $newPatientData = [];
    $newEmployerData = [];
    $sets = "";
    $fres = sqlStatement("SELECT * FROM layout_options " .
        "WHERE form_id = ? AND uor > 0 AND field_id != '' AND " .
        "edit_options != 'H' AND edit_options NOT LIKE '%0%' " .
        "ORDER BY group_id, seq", [$formname]);
    require_once($srcdir . "/validation/LBF_Validation.php");
    $layoutConstraintJson = LbfValidation::generate_validate_constraints($formname);
    $layoutRules = \OpenEMR\Common\Forms\LayoutFieldConstraint::map(is_string($layoutConstraintJson) ? $layoutConstraintJson : '');
    $layoutRuleRejected = false;
    $rejectedTitles = [];
    $rejectedMayBeHidden = false;
    while ($frow = sqlFetchArray($fres)) {
        $field_id = $frow['field_id'];
        $data_type = $frow['data_type'];
        // If the field was not in the web form, skip it.
        // Except if it's checkboxes, if unchecked they are not returned.
        //
        // if ($data_type != 21 && !isset($_POST["form_$field_id"])) continue;
        //
        // The above statement commented out 2015-01-12 because a LBF plugin might conditionally
        // disable a field that is not applicable, and we need the ability to clear out the old
        // garbage in there so it does not show up in the "report" view of the data.  So we will
        // trust that it's OK to clear any field that is defined in the layout but not returned
        // by the form.
        //
        if ($data_type == 31) {
            continue; // skip static text fields
        }
        $fieldKey = is_string($field_id) ? $field_id : '';
        $rememberRejected = static function () use (&$redisplayOnlyValues, &$rejectedTitles, &$rejectedMayBeHidden, $fieldKey, $data_type, $frow): void {
            if ($fieldKey === '') {
                return;
            }
            $title = is_string($frow['title'] ?? null) ? trim($frow['title']) : '';
            $rejectedTitles[] = $title === '' ? $fieldKey : xl_layout_label($title);
            if (!in_array($frow['conditions'] ?? '', ['', null, 'a:0:{}'], true)) {
                $rejectedMayBeHidden = true;
            }
            $request = \OpenEMR\Common\Http\CurrentRequest::get()->request->all();
            $posted = $request['form_' . $fieldKey] ?? null;
            $type = is_numeric($data_type) ? (int) $data_type : 0;
            // Multi-select lists and compound fields (notes with status and date, smoking
            // status, list with comment) store one "|"-joined value. Rebuild it from every
            // posted control so the companion values come back on redisplay too.
            if (in_array($type, [28, 32, 33, 36, 44, 45, 46, 52], true)) {
                try {
                    $rebuilt = get_layout_form_value($frow);
                } catch (\DateMalformedStringException) {
                    $rebuilt = null;
                }
                if (is_string($rebuilt)) {
                    $redisplayOnlyValues[$fieldKey] = $rebuilt;
                    return;
                }
                if ($type === 28 && is_scalar($posted)) {
                    // The date did not parse. Keep the notes and the status.
                    $status = $request['radio_' . $fieldKey] ?? '';
                    $status = is_scalar($status) && (string) $status !== '' ? (string) $status : '0';
                    $redisplayOnlyValues[$fieldKey] = str_replace('|', ' ', trim((string) $posted)) . '|' . $status . '|';
                    return;
                }
            }
            if (is_scalar($posted)) {
                $redisplayOnlyValues[$fieldKey] = trim((string) $posted);
                return;
            }
            // Multi-entry types post one value per option. Rebuild the stored
            // "key:value|..." form that the field display reads back.
            if (!is_array($posted)) {
                return;
            }
            $parts = [];
            if ($type === 21) {
                $listId = $frow['list_id'] ?? '';
                if (in_array($listId, ['', 0, '0', false], true)) {
                    $redisplayOnlyValues[$fieldKey] = $posted === [] ? '' : xl('Yes');
                    return;
                }
                foreach ($posted as $key => $entry) {
                    $parts[] = (string) $key;
                }
            } elseif (in_array($type, [22, 23, 25], true)) {
                foreach ($posted as $key => $entry) {
                    if (!is_scalar($entry)) {
                        continue;
                    }
                    $text = str_replace('|', ' ', (string) $entry);
                    if ($type === 22) {
                        $parts[] = $key . ':' . $text;
                        continue;
                    }
                    if ($type === 23) {
                        $radios = $request['radio_' . $fieldKey] ?? [];
                        $choice = is_array($radios) ? ($radios[$key] ?? null) : null;
                        $choice = (in_array($choice, [null, '', '0', 0, false], true)) ? '0' : (is_scalar($choice) ? (string) $choice : '0');
                    } else {
                        $checks = $request['check_' . $fieldKey] ?? [];
                        $checked = is_array($checks) ? ($checks[$key] ?? null) : null;
                        $choice = (in_array($checked, [null, '', '0', 0, false], true)) ? '0' : '1';
                    }
                    $parts[] = $key . ':' . $choice . ':' . $text;
                }
            } else {
                return;
            }
            $redisplayOnlyValues[$fieldKey] = implode('|', $parts);
        };
        $layoutRule = $fieldKey !== '' ? ($layoutRules['form_' . $fieldKey] ?? null) : null;
        if (($data_type === 4 || $data_type === '4') && is_array($layoutRule)) {
            $postedDate = \OpenEMR\Common\Http\CurrentRequest::get()->request->all()['form_' . $fieldKey] ?? null;
            $typedFormat = $layoutRule['format'] ?? null;
            if (is_string($typedFormat) && $typedFormat !== '') {
                $typedFormat = ['pattern' => $typedFormat];
            }
            if (
                is_string($postedDate)
                && is_array($typedFormat)
                && \OpenEMR\Common\Forms\LayoutFieldConstraint::rejects(trim($postedDate), ['format' => $typedFormat]) !== null
            ) {
                $layoutRuleRejected = true;
                $rememberRejected();
                continue;
            }
        }
        try {
            $value = get_layout_form_value($frow);
        } catch (\DateMalformedStringException) {
            $layoutRuleRejected = true;
            $rememberRejected();
            continue;
        }
        $editOptions = is_string($frow['edit_options'] ?? null) ? $frow['edit_options'] : '';
        $writeOnceUnchanged = false;
        if (
            is_array($layoutRule)
            && is_scalar($value)
            && LayoutsUtils::isOption($editOptions, '1')
            && ($formid || in_array($frow['source'] ?? '', ['D', 'H', 'E', 'V'], true))
        ) {
            $storedWriteOnce = lbf_current_value($frow, $formid, $visitid);
            $writeOnceUnchanged = \OpenEMR\Common\Forms\LayoutFieldConstraint::isUnchangedWriteOnce(
                $editOptions,
                $storedWriteOnce,
                $value
            );
        }
        if (is_array($layoutRule) && is_scalar($value) && !$writeOnceUnchanged) {
            $storedRule = $layoutRule;
            // A date field is already YYYY-MM-DD here. The display pattern describes the typed text.
            if ($data_type === 4 || $data_type === '4') {
                unset($storedRule['format']);
            }
            $dateFormat = OEGlobalsBag::getInstance()->getInt('date_display_format');
            // A type-4 date is already converted here, and 1/2/2020 becomes 2020-1-2,
            // which the date rules refuse. Check the text the user posted instead.
            $checkedValue = (string) $value;
            if (($data_type === 4 || $data_type === '4') && isset($postedDate) && is_string($postedDate)) {
                $checkedValue = trim($postedDate);
            } elseif (is_numeric($data_type) && in_array((int) $data_type, [28, 32, 46], true)) {
                // These store a joined value such as "notes|status|date". The browser checks
                // the primary control form_<field>, so check the text posted there.
                $postedPrimary = \OpenEMR\Common\Http\CurrentRequest::get()->request->all()['form_' . $fieldKey] ?? '';
                $checkedValue = is_scalar($postedPrimary) ? trim((string) $postedPrimary) : '';
            }
            $checkedValue = \OpenEMR\Common\Forms\LayoutFieldConstraint::submittedText($checkedValue, $data_type);
            // Multi-entry layout types (e.g. types 21, 22, 23, 25) post form_<field>[<option>] arrays.
            // Check each non-empty posted scalar entry, matching the client-side group check.
            $checkedValues = [$checkedValue];
            $postedGroup = \OpenEMR\Common\Http\CurrentRequest::get()->request->all()['form_' . $fieldKey] ?? null;
            if (is_array($postedGroup)) {
                $checkedValues = [];
                array_walk_recursive($postedGroup, static function (mixed $postedEntry) use (&$checkedValues): void {
                    if (is_scalar($postedEntry) && trim((string) $postedEntry) !== '') {
                        $checkedValues[] = trim((string) $postedEntry);
                    }
                });
            }
            $ruleFailed = false;
            foreach ($checkedValues as $checkedEntry) {
                if (\OpenEMR\Common\Forms\LayoutFieldConstraint::rejects($checkedEntry, $storedRule, $dateFormat) !== null) {
                    $ruleFailed = true;
                    break;
                }
            }
            if ($ruleFailed) {
                $layoutRuleRejected = true;
                $rememberRejected();
                continue;
            }
            $keepsTime = LayoutsUtils::isOption($editOptions, 'F');
            if (!$keepsTime && ($data_type === 4 || $data_type === '4') && isset($postedDate) && is_string($postedDate) && trim($postedDate) !== '') {
                $normalizedDate = \OpenEMR\Common\Forms\LayoutFieldConstraint::normalizeDate(trim($postedDate), $dateFormat);
                if ($normalizedDate !== null) {
                    $value = $normalizedDate;
                }
            }
        }
        // If edit option P or Q, save to the appropriate different table and skip the rest.
        $source = $frow['source'];
        if (!$formid && $fieldKey !== '' && in_array($source, ['D', 'H', 'E', 'V'], true)) {
            // Shown again if another field is refused. Nothing is saved from here.
            $postedChartValues[$fieldKey] = $value;
        }
        if ($source == 'D' || $source == 'H') {
            // Save to patient_data, employer_data or history_data.
            if ($source == 'H') {
                // Do not call updateHistoryData() here! That would create multiple rows
                // in the history_data table for a single form save.
                $newhistorydata[$field_id] = $value;
            } elseif (str_starts_with((string) $field_id, 'em_')) {
                $employerCol = substr((string) $field_id, 3);
                if ($employerCol !== '') {
                    $newEmployerData[$employerCol] = $value;
                }
            } else {
                if (!is_string($field_id)) {
                    throw new \OpenEMR\Common\Database\SqlQueryException('', 'The layout column cannot be saved.');
                }
                $newPatientData[$field_id] = $value;
                if (!$formid) {
                    $deferredNewFormWrites[] = ['patient', $field_id, $value];
                } else {
                    QueryUtils::sqlStatementThrowException(LayoutColumnUpdate::patientStatement($field_id), [$value, $pid]);
                }
            }
            continue;
        }
        if ($source == 'E') {
            // Save to shared_attributes. Can't delete entries for empty fields because with the P option
            // it's important to know when a current empty value overrides a previous value.
            if (!$formid) {
                $deferredNewFormWrites[] = ['shared', $field_id, $value];
            } else {
                QueryUtils::sqlStatementThrowException(
                    "REPLACE INTO shared_attributes SET " .
                    "pid = ?, encounter = ?, field_id = ?, last_update = NOW(), " .
                    "user_id = ?, field_value = ?",
                    [$pid, $visitid, $field_id, $session->get('authUserID'), $value]
                );
            }
            continue;
        }
        if ($source == 'V') {
            // Save to form_encounter.
            if (!is_string($field_id)) {
                throw new \OpenEMR\Common\Database\SqlQueryException('', 'The layout column cannot be saved.');
            }
            if (!$formid) {
                $deferredNewFormWrites[] = ['encounter', $field_id, $value];
            } else {
                QueryUtils::sqlStatementThrowException(LayoutColumnUpdate::encounterStatement($field_id), [$value, $pid, $visitid]);
            }
            continue;
        }

        // It's a normal form field, save to lbf_data.
        if ($formid) { // existing form
            if ($value === '') {
                $query = "DELETE FROM lbf_data WHERE " .
                    "form_id = ? AND field_id = ?";
                sqlStatement($query, [$formid, $field_id]);
            } else {
                $query = "REPLACE INTO lbf_data SET field_value = ?, " .
                    "form_id = ?, field_id = ?";
                sqlStatement($query, [$value, $formid, $field_id]);
            }
        } else { // new form
            if (is_string($field_id)) {
                $postedNewFormValues[$field_id] = $value;
            }
        }
    } // end while save

    if ($layoutRuleRejected) {
        $skippedRule = xl('A value was not saved because it does not match the rule for this field') . ': '
            . implode(', ', $rejectedTitles) . '.';
        if ($rejectedMayBeHidden) {
            // The browser does not check a field that a skip condition hides, so the user may not see it.
            $skippedRule .= ' ' . xl('If you do not see the field, change the answer that hides it.');
        }
        $alertmsg = trim($alertmsg . ' ' . $skippedRule);
    }

    if (!$formid && !$layoutRuleRejected) {
        // Creating a new form. Get the new form_id by inserting and deleting a dummy row.
        // This is necessary to create the form instance even if it has no native data.
        $newid = sqlInsert("INSERT INTO lbf_data " .
            "( field_id, field_value ) VALUES ( '', '' )");
        QueryUtils::sqlStatementThrowException("DELETE FROM lbf_data WHERE form_id = ? AND " .
            "field_id = ''", [$newid]);
        (new FormService())->addForm($visitid, $formtitle, $newid, $formname, $pid, $userauthorized);
        foreach ($postedNewFormValues as $postedFieldId => $postedValue) {
            if ($postedValue !== '') {
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO lbf_data " .
                    "( form_id, field_id, field_value ) VALUES ( ?, ?, ? )",
                    [$newid, $postedFieldId, $postedValue]
                );
            }
        }
        foreach ($deferredNewFormWrites as $deferredWrite) {
            [$deferredKind, $deferredField, $deferredValue] = $deferredWrite;
            if ($deferredKind === 'patient') {
                QueryUtils::sqlStatementThrowException(LayoutColumnUpdate::patientStatement($deferredField), [$deferredValue, $pid]);
            } elseif ($deferredKind === 'shared') {
                QueryUtils::sqlStatementThrowException(
                    "REPLACE INTO shared_attributes SET " .
                    "pid = ?, encounter = ?, field_id = ?, last_update = NOW(), " .
                    "user_id = ?, field_value = ?",
                    [$pid, $visitid, $deferredField, $session->get('authUserID'), $deferredValue]
                );
            } elseif ($deferredKind === 'encounter') {
                QueryUtils::sqlStatementThrowException(LayoutColumnUpdate::encounterStatement($deferredField), [$deferredValue, $pid, $visitid]);
            }
        }
        if (array_key_exists('form_issue_id', \OpenEMR\Common\Http\CurrentRequest::get()->request->all())) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE forms SET issue_id = ? WHERE formdir = ? AND form_id = ? AND deleted = 0",
                [\OpenEMR\Common\Http\CurrentRequest::get()->request->all()['form_issue_id'], $formname, $newid]
            );
        }
        if (array_key_exists('form_provider_id', \OpenEMR\Common\Http\CurrentRequest::get()->request->all())) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE forms SET provider_id = ? WHERE formdir = ? AND form_id = ? AND deleted = 0",
                [\OpenEMR\Common\Http\CurrentRequest::get()->request->all()['form_provider_id'], $formname, $newid]
            );
        }
        $formid = $newid;
    }

    // Save any history data that was collected above.
    if (!empty($newhistorydata) && ($formid || !$layoutRuleRejected)) {
        updateHistoryData($pid, $newhistorydata);
    }
    // Occupation and industry on the patient form are mirrored onto employer_data.
    // Any other patient field must not blank those columns.
    if ($formid || !$layoutRuleRejected) {
        if (!OEGlobalsBag::getInstance()->getBoolean('omit_employers')) {
            if (array_key_exists('occupation', $newPatientData)) {
                $newEmployerData['occupation'] = $newPatientData['occupation'];
            }
            if (array_key_exists('industry', $newPatientData)) {
                $newEmployerData['industry'] = $newPatientData['industry'];
            }
        }
        if ($newEmployerData !== []) {
            (new EmployerService())->updateEmployerData($pid, $newEmployerData);
        }
    }

    if (isset($fs)) {
        $bill = is_array($_POST['form_fs_bill']) ? $_POST['form_fs_bill'] : null;
        $prod = is_array($_POST['form_fs_prod']) ? $_POST['form_fs_prod'] : null;
        $inventoryAlert = $fs->checkInventory($prod);
        if (!is_string($inventoryAlert)) {
            $inventoryAlert = '';
        }
        if ($inventoryAlert !== '') {
            if ($alertmsg === '') {
                $alertmsg = $inventoryAlert;
            } else {
                $alertmsg = $alertmsg . ' ' . $inventoryAlert;
            }
        }
        // If there is an inventory error then no services or products will be saved, and
        // the form will be redisplayed with an error alert and everything else saved.
        // A rejected clinical field is not saved, so neither are its charges.
        if ($inventoryAlert === '' && !$layoutRuleRejected) {
            // The save prices a new line at the patient's level when the user can't see prices.
            $fs->updatePriceLevel($_POST['form_fs_pricelevel']);
            $fs->save($bill, $prod, null, null);
        }
    }

    if (!$alertmsg && !empty($_POST['bn_save_close'])) {
        $alertmsg = FeeSheet::closeVisit($pid, $visitid);
    }

    if (!$alertmsg && !$from_issue_form && empty($_POST['bn_save_continue'])) {
        // Support custom behavior at save time, such as going to another form.
        if (function_exists($formname . '_save_exit')) {
            if (($formname . '_save_exit')()) {
                exit;
            }
        }
        formHeader("Redirecting....");
        // If Save and Print, write the JavaScript to open a window for printing.
        if (!empty($_POST['bn_save_print'])) {
            echo "<script>\n" .
                "top.restoreSession();\n" .
                "window.open(" . js_escape($rootdir . '/forms/LBF/printable.php?' . QueryString::buildUntyped([
                    'formname' => $formname,
                    'formid' => $formid,
                    'visitid' => $visitid,
                    'patientid' => $pid,
                ])) . ", '_blank');\n" .
                "</script>\n";
        }
        formJump();
        formFooter();
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(['opener', 'common', 'datetime-picker', 'select2']); ?>

    <style>

        div.section {
            border: 1px solid var(--primary);
            margin: 0 0 0 0.8125rem;
            padding: 0.4375rem;
        }

        .RS {
            border-style: solid;
            border-width: 0 0 1px 0;
            border-color: var(--gray600);
        }

        .RO {
            border-width: 1px solid var(--gray600) !important;
        }

        .linkcolor {
            color: blue;
        }

    </style>

    <?php require_once OEGlobalsBag::getInstance()->getSrcDir() . "/options.js.php"; ?>

    <!-- LiterallyCanvas support -->
    <?php
    require_once($srcdir . "/validation/LBF_Validation.php");
    $layoutConstraintJson = LbfValidation::generate_validate_constraints($formname);
    $layoutConstraintRules = \OpenEMR\Common\Forms\LayoutFieldConstraint::activeRules(
        \OpenEMR\Common\Forms\LayoutFieldConstraint::map(is_string($layoutConstraintJson) ? $layoutConstraintJson : '')
    );
    echo lbf_canvas_head()
        . "<script>\nvar lbfConstraintPayload = "
        . \OpenEMR\Common\Utils\Json::encode([
            'message' => xl('The value does not match the rule for this field'),
            'dateFormat' => OEGlobalsBag::getInstance()->getInt('date_display_format'),
            'today' => date('Y-m-d'),
            'timeZone' => date_default_timezone_get(),
            'rules' => $layoutConstraintRules,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . ";\n"
        . \OpenEMR\Common\Forms\LayoutFieldConstraint::checkerSource()
        . "</script>\n";
    ?>
    <?php echo signer_head(); ?>

    <script>

        // Support for beforeunload handler.
        var somethingChanged = false;

        function verifyCancel() {
            if (somethingChanged) {
                if (!confirm(<?php echo xlj('You have unsaved changes. Do you really want to close this form?'); ?>)) {
                    return false;
                }
            }
            somethingChanged = false;
            parent.closeTab(window.name, false);
        }

        $(function () {

            if (window.tabbify) {
                tabbify();
            }
            if (window.checkSkipConditions) {
                checkSkipConditions();
            }

            $(".select-dropdown").select2({
                theme: "bootstrap4",
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/select2.js.php'; ?>
            });
            if (typeof error !== 'undefined') {
                if (error) {
                    alertMsg(error);
                }
            }

            $(".iframe_medium").on('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                let url = $(this).attr('href');
                url = encodeURI(url);
                dlgopen('', '', 950, 650, '', '', {
                    buttons: [
                        {text: <?php echo xlj('Close'); ?>, close: true, style: 'default btn-sm'}
                    ],
                    type: 'iframe',
                    url: url
                });
            });

            // Support for beforeunload handler.
            $('.lbfdata input, .lbfdata select, .lbfdata textarea').change(function () {
                somethingChanged = true;
            });
            window.addEventListener("beforeunload", function (e) {
                if (somethingChanged && !top.timed_out) {
                    var msg = <?php echo xlj('You have unsaved changes.'); ?>;
                    e.returnValue = msg;     // Gecko, Trident, Chrome 34+
                    return msg;              // Gecko, WebKit, Chrome <34
                }
            });

            $('.datepicker').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = false; ?>
                <?php $datetimepicker_maxDate = false; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
            $('.datetimepicker').datetimepicker({
                <?php $datetimepicker_timepicker = true; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = false; ?>
                <?php $datetimepicker_maxDate = false; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
            $('.datepicker-past').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = false; ?>
                <?php $datetimepicker_maxDate = '+1970/01/01'; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
            $('.datetimepicker-past').datetimepicker({
                <?php $datetimepicker_timepicker = true; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = false; ?>
                <?php $datetimepicker_maxDate = '+1970/01/01'; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
            $('.datepicker-future').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = '-1970/01/01'; ?>
                <?php $datetimepicker_maxDate = false; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
            $('.datetimepicker-future').datetimepicker({
                <?php $datetimepicker_timepicker = true; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php $datetimepicker_minDate = '-1970/01/01'; ?>
                <?php $datetimepicker_maxDate = false; ?>
                <?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'; ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
        });

        var mypcc = <?php echo OEGlobalsBag::getInstance()->getInt('phone_country_code'); ?>;

        // Supports customizable forms.
        function divclick(cb, divid) {
            var divstyle = document.getElementById(divid).style;
            if (cb.checked) {
                divstyle.display = 'block';
            } else {
                divstyle.display = 'none';
            }
            return true;
        }

        // The ID of the input element to receive a found code.
        var current_sel_name = '';

        // This is for callback by the find-code popup.
        // Appends to or erases the current list of related codes.
        function set_related(codetype, code, selector, codedesc) {
            var f = document.forms[0];
            <?php if (isset($fs)) { ?>
            // This is the case of selecting a code for the Fee Sheet:
            if (!current_sel_name) {
                if (code) {
                    const params = new URLSearchParams({
                        code: code,
                        codetype: codetype,
                        csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>,
                        pricelevel: f.form_fs_pricelevel ? f.form_fs_pricelevel.value : "",
                        selector: selector
                    });
                    $.getScript('<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/ajax/code_attributes_ajax.php?' + params);
                }
                return '';
            }
            <?php } ?>
            // frc will be the input element containing the codes.
            // frcd, if set, will be the input element containing their descriptions.
            var frc = f[current_sel_name];
            var frcd;
            var matches = current_sel_name.match(/^(.*)__desc$/);
            if (matches) {
                frcd = frc;
                frc = f[matches[1]];
            }
            // Allow only one code in a field unless edit option E is present.
            var s = '';
            var sd = '';
            if ((' ' + frc.className + ' ').indexOf(' EditOptionE ') > -1) {
                s = frc.value;
                sd = frcd ? frcd.value : s;
            }
            //
            if (code) {
                if (s.length > 0) {
                    s += ';';
                    sd += ';';
                }
                s += codetype + ':' + code;
                sd += codedesc;
            } else {
                s = '';
                sd = '';
            }
            frc.value = s;
            if (frcd) frcd.value = sd;
            return '';
        }

        // This invokes the "dynamic" find-code popup.
        function sel_related(elem, codetype) {
            current_sel_name = elem ? elem.name : '';
            var url = '<?php echo $rootdir ?>/patient_file/encounter/find_code_dynamic.php';
            if (codetype) url += '?codetype=' + encodeURIComponent(codetype);
            dlgopen(url, '_blank', 800, 500);
        }

        // Compute the length of a string without leading and trailing spaces.
        function trimlen(s) {
            var i = 0;
            var j = s.length - 1;
            for (; i <= j && s.charAt(i) == ' '; ++i) ;
            for (; i <= j && s.charAt(j) == ' '; --j) ;
            if (i > j) return 0;
            return j + 1 - i;
        }

        // This capitalizes the first letter of each word in the passed input
        // element.  It also strips out extraneous spaces.
        function capitalizeMe(elem) {
            var a = elem.value.split(' ');
            var s = '';
            for (var i = 0; i < a.length; ++i) {
                if (a[i].length > 0) {
                    if (s.length > 0) s += ' ';
                    s += a[i].charAt(0).toUpperCase() + a[i].substring(1);
                }
            }
            elem.value = s;
        }

        // Validation logic for form submission.
        // Added prevent restoreSession for remotes
        var submitButtonName = '';

        function validate(f, restore = true) {
            var errMsgs = new Array(); if (typeof lbfApplyLayoutConstraints === "function" && lbfApplyLayoutConstraints(f) === false) return false;
            <?php generate_layout_validation($formname); ?>
            // Validation for Fee Sheet stuff. Skipping this because CV decided (2015-11-03)
            // that these warning messages are not appropriate for layout based visit forms.
            //
            // if (window.jsLineItemValidation && !jsLineItemValidation(f)) return false;

            if (submitButtonName == 'bn_save_close') {
                // For "Save and Close Visit" we check for unsaved form data in the sibling iframes.
                for (var i = 0; i < parent.frames.length; ++i) {
                    var w = parent.frames[i];
                    var tmpId = w.name;
                    if (tmpId.indexOf('enctabs-') == 0 && tmpId != window.name) {
                        if (typeof w.somethingChanged !== 'undefined' && w.somethingChanged) {
                            alert(<?php echo xlj('Hold on! You have unsaved changes in another form. Please just Save this form and then complete the other one.'); ?>);
                            return false;
                        }
                    }
                }
            }

            somethingChanged = false; // turn off "are you sure you want to leave"
            if (restore) {
                top.restoreSession();
            }

            return errMsgs.length == 0;
        }

        // Called to open the data entry form of a specified encounter form instance.
        // TBD: Move this to TabsWrapper.class.php.
        function openLBFEncounterForm(formdir, formname, formid) {
            top.restoreSession();
            const params = new URLSearchParams({
                formname: formdir,
                id: formid
            });
            const url = '<?php echo "$rootdir/patient_file/encounter/view_form.php?" ?>' + params;
            parent.twAddFrameTab('enctabs', formname, url);
            return false;
        }

        function openLBFNewForm(formdir, formname) {
            top.restoreSession();
            var url = '<?php echo "$rootdir/patient_file/encounter/load_form.php?formname=" ?>' +
                encodeURIComponent(formdir);
            parent.twAddFrameTab('enctabs', formname, url);
        }

        <?php
        if (isset($fs)) {
        // jsLineItemValidation() function for the fee sheet stuff.
            echo $fs->jsLineItemValidation('form_fs_bill', 'form_fs_prod');
            ?>

        // Add a service line item.
        function fs_append_service(code_type, code, desc, price) {
            var telem = document.getElementById('fs_services_table');
            var lino = telem.rows.length - 1;
            var trelem = telem.insertRow(telem.rows.length);
            trelem.innerHTML =
                "<td class='text border-top-0'>" + code + "&nbsp;</td>" +
                "<td class='text border-top-0'>" + desc + "&nbsp;</td>" +
                "<td class='text border-top-0'>" +
                "<select class='form-control' name='form_fs_bill[" + lino + "][provid]'>" +
                <?php echo js_escape((string) $fs->genProviderOptionList('-- ' . xl('Default') . ' --')) ?> +
                "</select>&nbsp;" +
                "</td>" +
                "<td class='text border-top-0 text-right'>" + price + "&nbsp;</td>" +
                "<td class='text border-top-0 text-right'>" +
                "<input type='checkbox' name='form_fs_bill[" + lino + "][del]' value='1' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][code_type]' value='" + code_type + "' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][code]'      value='" + code + "' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][price]'     value='" + price + "' />" +
                "</td>";
        }

        // Add a product line item.
        function fs_append_product(code_type, code, desc, price, warehouses) {
            var telem = document.getElementById('fs_products_table');
            if (!telem) {
                alert(<?php echo xlj('A product was selected but there is no product section in this form.'); ?>);
                return;
            }
            var lino = telem.rows.length - 1;
            var trelem = telem.insertRow(telem.rows.length);
            trelem.innerHTML =
                "<td class='text border-top-0'>" + desc + "&nbsp;</td>" +
                "<td class='text border-top-0'>" +
                "<select class='form-control' name='form_fs_prod[" + lino + "][warehouse]'>" + warehouses + "</select>&nbsp;" +
                "</td>" +
                "<td class='text border-top-0 text-right'>" +
                "<input type='text' class='form-control' name='form_fs_prod[" + lino + "][units]' size='3' value='1' />&nbsp;" +
                "</td>" +
                "<td class='text border-top-0 text-right'>" + price + "&nbsp;</td>" +
                "<td class='text border-top-0 text-right'>" +
                "<input type='checkbox' name='form_fs_prod[" + lino + "][del]'     value='1' />" +
                "<input type='hidden'   name='form_fs_prod[" + lino + "][drug_id]' value='" + code + "' />" +
                "<input type='hidden'   name='form_fs_prod[" + lino + "][price]'   value='" + price + "' />" +
                "</td>";
        }

        // Add a diagnosis line item.
        function fs_append_diag(code_type, code, desc) {
            var telem = document.getElementById('fs_diags_table');
            // Adding 1000 because form_fs_bill[] is shared with services and we want to avoid collisions.
            var lino = telem.rows.length - 1 + 1000;
            var trelem = telem.insertRow(telem.rows.length);
            trelem.innerHTML =
                "<td class='text border-top-0'>" + code + "&nbsp;</td>" +
                "<td class='text border-top-0'>" + desc + "&nbsp;</td>" +
                "<td class='text border-top-0 text-right'>" +
                "<input type='checkbox' name='form_fs_bill[" + lino + "][del]' value='1' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][code_type]' value='" + code_type + "' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][code]'      value='" + code + "' />" +
                "<input type='hidden' name='form_fs_bill[" + lino + "][price]'     value='" + 0 + "' />" +
                "</td>";
        }

        // Respond to clicking a checkbox for adding (or removing) a specific service.
        function fs_service_clicked(cb) {
            var f = cb.form;
            // The checkbox value is a JSON array containing the service's code type, code, description,
            // and price for each price level.
            var a = JSON.parse(cb.value);
            if (!cb.checked) {
                // The checkbox was UNchecked.
                // Find last row with a matching code_type and code and set its del flag.
                var telem = document.getElementById('fs_services_table');
                var lino = telem.rows.length - 2;
                for (; lino >= 0; --lino) {
                    var pfx = "form_fs_bill[" + lino + "]";
                    if (f[pfx + "[code_type]"].value == a[0] && f[pfx + "[code]"].value == a[1]) {
                        f[pfx + "[del]"].checked = true;
                        break;
                    }
                }
                return;
            }
            const params = new URLSearchParams({
                code: a[1],
                codetype: a[0],
                csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>,
                pricelevel: f.form_fs_pricelevel.value
            });
            $.getScript('<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/ajax/code_attributes_ajax.php?' + params);
        }

        // Respond to clicking a checkbox for adding (or removing) a specific product.
        function fs_product_clicked(cb) {
            var f = cb.form;
            // The checkbox value is a JSON array containing the product's code type, code and selector.
            var a = JSON.parse(cb.value);
            if (!cb.checked) {
                // The checkbox was UNchecked.
                // Find last row with a matching product ID and set its del flag.
                var telem = document.getElementById('fs_products_table');
                var lino = telem.rows.length - 2;
                for (; lino >= 0; --lino) {
                    var pfx = "form_fs_prod[" + lino + "]";
                    if (f[pfx + "[code_type]"].value == a[0] && f[pfx + "[code]"].value == a[1]) {
                        f[pfx + "[del]"].checked = true;
                        break;
                    }
                }
                return;
            }
            const params = new URLSearchParams({
                code: a[1],
                codetype: a[0],
                csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>,
                pricelevel: f.form_fs_pricelevel.value,
                selector: a[2]
            });
            $.getScript('<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/ajax/code_attributes_ajax.php?' + params);
        }

        // Respond to clicking a checkbox for adding (or removing) a specific diagnosis.
        function fs_diag_clicked(cb) {
            var f = cb.form;
            // The checkbox value is a JSON array containing the diagnosis's code type, code, description.
            var a = JSON.parse(cb.value);
            if (!cb.checked) {
                // The checkbox was UNchecked.
                // Find last row with a matching code_type and code and set its del flag.
                var telem = document.getElementById('fs_diags_table');
                var lino = telem.rows.length - 2 + 1000;
                for (; lino >= 0; --lino) {
                    var pfx = "form_fs_bill[" + lino + "]";
                    if (f[pfx + "[code_type]"].value == a[0] && f[pfx + "[code]"].value == a[1]) {
                        f[pfx + "[del]"].checked = true;
                        break;
                    }
                }
                return;
            }
            const params = new URLSearchParams({
                code: a[1],
                codetype: a[0],
                csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>,
                pricelevel: f.form_fs_pricelevel ? f.form_fs_pricelevel.value : ""
            });
            $.getScript('<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/ajax/code_attributes_ajax.php?' + params);
        }

        // Respond to selecting a package of codes.
        function fs_package_selected(sel) {
            var f = sel.form;
            // The option value is an encoded string of code types and codes.
            if (sel.value) {
                const params = new URLSearchParams({
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>,
                    list: sel.value,
                    pricelevel: f.form_fs_pricelevel ? f.form_fs_pricelevel.value : ""
                });
                $.getScript('<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/ajax/code_attributes_ajax.php?' + params);
            }
            sel.selectedIndex = 0;
        }

        // This is called back by code_attributes_ajax.php to complete the appending of a line item.
        function code_attributes_handler(codetype, code, desc, price, warehouses) {
            if (codetype == 'PROD') {
                fs_append_product(codetype, code, desc, price, warehouses);
            } else if (codetype == 'ICD9' || codetype == 'ICD10') {
                fs_append_diag(codetype, code, desc);
            } else {
                fs_append_service(codetype, code, desc, price);
            }
        }

        function warehouse_changed(sel) {
            if (!confirm(<?php echo xlj('Do you really want to change Warehouse?'); ?>)) {
                // They clicked Cancel so reset selection to its default state.
                for (var i = 0; i < sel.options.length; ++i) {
                    sel.options[i].selected = sel.options[i].defaultSelected;
                }
            }
        }

        <?php } // end if (isset($fs))

        if (function_exists($formname . '_javascript')) {
            ($formname . '_javascript')();
        }
        ?>

    </script>
</head>

<body class="body_top"<?php if ($from_issue_form) {
    echo " style='background-color:var(--white)'";
                      } ?>>
    <!-- Set as a container until xl breakpoint then make fluid. -->
    <div class="container-xl">
        <?php
        // form-inline is more consistent with the fact that LBFs are not designed for
        // small devices. In particular we prefer horizontal arrangement of multiple
        // items in the same row and column.
        echo "<form method='post' class='form-inline' " .
            "action='" . attr($rootdir . '/forms/LBF/new.php?' . QueryString::buildUntyped([
                'formname' => $formname,
                'id' => $formid,
                'formOrigin' => $form_origin,
                'isPortal' => $patient_portal,
            ])) . "' " .
            "onsubmit='return validate(this)'>\n";
        ?>
        <!-- row width will size to col content width -->
        <!-- We need all possible viewport width sjp w-100 -->
        <div class="row w-100 overflow-auto">
            <div class="col-12">
                <?php
                if (!$from_trend_form) {
                    $enrow = sqlQuery("SELECT p.fname, p.mname, p.lname, p.cmsportal_login, " .
                        "fe.date FROM " .
                        "form_encounter AS fe, forms AS f, patient_data AS p WHERE " .
                        "p.pid = ? AND f.pid = p.pid AND f.encounter = ? AND " .
                        "f.formdir = 'newpatient' AND f.deleted = 0 AND " .
                        "fe.id = f.form_id LIMIT 1", [$pid, $visitid]); ?>
                    <div class="row">
                        <div class="col-12">
                            <h3>
                                <?php echo text($formtitle);
                                if ($is_core) {
                                    echo " " . xlt('for') . ' ';
                                    echo text($enrow['fname'] ?? '') . ' ' . text($enrow['mname'] ?? '') . ' ' . text($enrow['lname'] ?? '');
                                    echo ' ' . xlt('on') . ' ' . text(oeFormatShortDate(substr($enrow['date'] ?? '', 0, 10)));
                                } ?>
                            </h3>
                            <?php
                            $firow = sqlQuery(
                                "SELECT issue_id, provider_id FROM forms WHERE " .
                                "formdir = ? AND form_id = ? AND deleted = 0",
                                [$formname, $formid]
                            );
                            $form_issue_id = empty($firow['issue_id']) ? 0 : intval($firow['issue_id']);
                            $default = empty($firow['provider_id']) ? ($session->get('authUserID') ?? null) : intval($firow['provider_id']);
                            if (!$formid && ($layoutRuleRejected ?? false) === true) {
                                $postedHeader = \OpenEMR\Common\Http\CurrentRequest::get()->request->all();
                                if (array_key_exists('form_issue_id', $postedHeader) && is_scalar($postedHeader['form_issue_id'])) {
                                    $form_issue_id = (int) $postedHeader['form_issue_id'];
                                }
                                if (array_key_exists('form_provider_id', $postedHeader) && is_scalar($postedHeader['form_provider_id'])) {
                                    $form_provider_id = (int) $postedHeader['form_provider_id'];
                                }
                            }

                            if (!$patient_portal) {
                                // Provider selector.
                                echo "&nbsp;&nbsp;";
                                echo xlt('Provider') . ": ";
                                echo "<select class='form-control' name='form_provider_id'>";
                                echo FeeSheetHtml::genProviderOptionList(
                                    '-- ' . xl("Please Select") . ' --',
                                    ($form_provider_id ?? '')
                                );
                                echo "</select>\n";
                            }

                            // If appropriate build a drop-down selector of issues of this type for this patient.
                            // We skip this if in an issue form tab because removing and adding visit form tabs is
                            // beyond the current scope of that code.
                            if (!empty($LBF_ISSUE_TYPE) && !$from_issue_form) {
                                echo "&nbsp;&nbsp;";
                                $query = "SELECT id, title, date, begdate FROM lists WHERE pid = ? AND type = ? " .
                                    "ORDER BY COALESCE(begdate, date) DESC, id DESC";
                                $ires = sqlStatement($query, [$pid, $LBF_ISSUE_TYPE]);
                                echo "<select name='form_issue_id'>\n";
                                echo " <option value='0'>-- " . xlt('Select Case') . " --</option>\n";
                                while ($irow = sqlFetchArray($ires)) {
                                    $issueid = $irow['id'];
                                    $issuedate = oeFormatShortDate(empty($irow['begdate']) ? $irow['date'] : $irow['begdate']);
                                    echo " <option value='" . attr($issueid) . "'";
                                    if ($issueid == $form_issue_id) {
                                        echo " selected";
                                    }
                                    echo ">" . text("$issuedate " . $irow['title']) . "</option>\n";
                                }
                                echo "</select>\n";
                            }
                            ?>
                        </div>
                    </div>
                    <?php
                } // end not from trend form
                ?>

                <!-- This is where a chart might display. -->
                <div id="chart"></div>
                <?php
                $shrow = getHistoryData($pid);

                $TOPCPR = empty($grparr['']['grp_columns']) ? 4 : $grparr['']['grp_columns'];

                $fres = sqlStatement("SELECT * FROM layout_options " .
                    "WHERE form_id = ? AND uor > 0 " .
                    "ORDER BY group_id, seq", [$formname]);
                $cell_count = 0;
                $item_count = 0;

                // This string is the active group levels. Each leading substring represents an instance of nesting.
                $group_levels = '';

                // This indicates if </table> will need to be written to end the fields in a group.
                $group_table_active = false;

                // This is an array keyed on forms.form_id for other occurrences of this
                // form type.  The maximum number of such other occurrences to display is
                // in list_options.option_value for this form's list item.  Values in this
                // array are work areas for building the ending HTML for each displayed row.
                //
                $historical_ids = [];

                // True if any data items in this form can be graphed.
                $form_is_graphable = false;

                $condition_str = '';

                while ($frow = sqlFetchArray($fres)) {
                    $this_group = $frow['group_id'];
                    $titlecols = $frow['titlecols'];
                    $datacols = $frow['datacols'];
                    $data_type = $frow['data_type'];
                    $field_id = $frow['field_id'];
                    $list_id = $frow['list_id'];
                    $edit_options = is_string($frow['edit_options']) ? $frow['edit_options'] : null;
                    $source = $frow['source'];
                    $jump_new_row = LayoutsUtils::isOption($edit_options, 'J');
                    $prepend_blank_row = LayoutsUtils::isOption($edit_options, 'K');

                    $CPR = empty($grparr[$this_group]['grp_columns']) ? $TOPCPR : $grparr[$this_group]['grp_columns'];

                    $graphable = LayoutsUtils::isOption($edit_options, 'G');
                    if ($graphable) {
                        $form_is_graphable = true;
                    }

                    if (LayoutsUtils::isOption($edit_options, 'EP') && $patient_portal) {
                        continue;
                    }

                    // Accumulate action conditions into a JSON expression for the browser side.
                    accumActionConditions($frow, $condition_str);

                    $currvalue = '';
                    $storedValue = '';
                    $keptPosted = false;
                    $keptRefused = false;
                    $retainedDateText = null;

                    if (LayoutsUtils::isOption($edit_options, 'H')) {
                        // This data comes from static history
                        if (isset($shrow[$field_id])) {
                            $currvalue = $shrow[$field_id];
                        }
                    } else {
                        $currvalue = lbf_current_value($frow, $formid, (!empty($is_lbf)) ? 0 : $encounter);
                        $storedValue = $currvalue;
                        if (($layoutRuleRejected ?? false) === true && is_string($field_id) && array_key_exists($field_id, $redisplayOnlyValues)) {
                            $currvalue = $redisplayOnlyValues[$field_id];
                            $keptPosted = true;
                            $keptRefused = true;
                            if ($data_type == 4) {
                                // Refused text as typed. Date formatting would scramble it.
                                $retainedDateText = $currvalue;
                            }
                        } elseif (!$formid && ($layoutRuleRejected ?? false) === true && is_string($field_id) && array_key_exists($field_id, $postedNewFormValues)) {
                            $currvalue = $postedNewFormValues[$field_id];
                            $keptPosted = true;
                        } elseif (!$formid && ($layoutRuleRejected ?? false) === true && is_string($field_id) && $currvalue !== false && array_key_exists($field_id, $postedChartValues)) {
                            $currvalue = $postedChartValues[$field_id];
                            $keptPosted = true;
                        }

                        if ($currvalue === false) {
                            continue; // column does not exist, should not happen
                        }

                        // Handle "P" edit option to default to the previous value of a form field.
                        if (!$keptPosted && !$from_trend_form && empty($currvalue) && LayoutsUtils::isOption($edit_options, 'P')) {
                            if ($source == 'F' && !$formid) {
                                // Form attribute for new form, get value from most recent form instance.
                                // Form attributes of existing forms are expected to have existing values.
                                $tmp = sqlQuery(
                                    "SELECT encounter, form_id FROM forms WHERE " .
                                    "pid = ? AND formdir = ? AND deleted = 0 " .
                                    "ORDER BY date DESC LIMIT 1",
                                    [$pid, $formname]
                                );
                                if (!empty($tmp['encounter'])) {
                                    $currvalue = lbf_current_value($frow, $tmp['form_id'], $tmp['encounter']);
                                }
                            } elseif ($source == 'E') {
                                // Visit attribute, get most recent value as of this visit.
                                // Even if the form already exists for this visit it may have a readonly value that only
                                // exists in a previous visit and was created from a different form.
                                $tmp = sqlQuery(
                                    "SELECT sa.field_value FROM form_encounter AS e1 " .
                                    "JOIN form_encounter AS e2 ON " .
                                    "e2.pid = e1.pid AND (e2.date < e1.date OR (e2.date = e1.date AND e2.encounter <= e1.encounter)) " .
                                    "JOIN shared_attributes AS sa ON " .
                                    "sa.pid = e2.pid AND sa.encounter = e2.encounter AND sa.field_id = ? " .
                                    "WHERE e1.pid = ? AND e1.encounter = ? " .
                                    "ORDER BY e2.date DESC, e2.encounter DESC LIMIT 1",
                                    [$field_id, $pid, $visitid]
                                );
                                if (isset($tmp['field_value'])) {
                                    $currvalue = $tmp['field_value'];
                                }
                            }
                        } // End "P" option logic.
                    }

                    // A new form has no stored data, so fall back to the field's
                    // configured default value. Restrict this to fields stored with
                    // the form: patient, history and visit fields belong to records
                    // that already exist, and saving writes them straight back, so a
                    // default there would overwrite a stored blank. An existing form
                    // is left alone as well, so a value the user deliberately cleared
                    // stays cleared.
                    $is_form_field = !in_array($source, ['D', 'H', 'E', 'V'], true);
                    $default_value = is_array($frow) ? ($frow['default_value'] ?? '') : '';
                    if (!$keptPosted && !$formid && $is_form_field && $default_value !== '' && ($currvalue === '' || $currvalue === null)) {
                        $currvalue = $default_value;
                    }

                    // A Write Once field is locked when its value is stored. Text put back after a refused
                    // save is not stored yet, so leave it open, unless it is an accepted default value.
                    if (is_array($frow) && $keptPosted && in_array($storedValue, ['', null], true)) {
                        $frow['write_once_open'] = $keptRefused || $currvalue !== $default_value;
                    }

                    $this_levels = $this_group;
                    $i = 0;
                    $mincount = min(strlen((string) $this_levels), strlen($group_levels));
                    while ($i < $mincount && $this_levels[$i] == $group_levels[$i]) {
                        ++$i;
                    }
                    // $i is now the number of initial matching levels.

                    // If ending a group or starting a subgroup, terminate the current row and its table.
                    if ($group_table_active && ($i != strlen($group_levels) || $i != strlen((string) $this_levels))) {
                        lbf_new_end_row();
                        echo $USING_BOOTSTRAP ? " </div>\n" : " </table>\n";
                        $group_table_active = false;
                    }

                    // Close any groups that we are done with.
                    while (strlen($group_levels) > $i) {
                        $gname = $grparr[$group_levels]['grp_title'];
                        $group_levels = substr($group_levels, 0, -1); // remove last character
                        // No div for an empty group name.
                        if (strlen((string) $gname)) {
                            echo "</div>\n";
                        }
                    }

                    // If there are any new groups, open them.
                    while ($i < strlen((string) $this_levels)) {
                        lbf_new_end_row();
                        if ($group_table_active) {
                            echo $USING_BOOTSTRAP ? " </div>\n" : " </table>\n";
                            $group_table_active = false;
                        }
                        $group_levels .= $this_levels[$i++];
                        $grouprow = $grparr[substr($group_levels, 0, $i)];
                        $gname = $grouprow['grp_title'];
                        $subtitle = xl_layout_label($grouprow['grp_subtitle']);
                        // Compute a short unique identifier for this group.
                        $group_seq = 'lbf' . $group_levels;
                        $group_name = $gname;

                        $display_style = $grouprow['grp_init_open'] ? 'block' : 'none';

                        // If group name is blank, no checkbox or div.
                        if (strlen((string) $gname)) {
                            // <label> was inheriting .justify-content-center from .form-inline,
                            // dunno why but we fix that here.
                            echo "<br /><span><label class='mb-1 justify-content-start' role='button'><input class='mr-1' type='checkbox' name='form_cb_" . attr($group_seq) . "' value='1' " . "onclick='return divclick(this," . attr_js('div_' . $group_seq) . ");'";
                            if ($display_style === 'block') {
                                echo " checked";
                            }
                            echo " /><strong>" . text(xl_layout_label($group_name)) . "</strong></label></span>\n";
                            // table-responsive removed below because it added a scrollbar regardless of screen width.
                            echo "<div id='div_" . attr($group_seq) . "' class='section clearfix' style='display:" . attr($display_style) . ";'>\n";
                        }

                        $group_table_active = true;


                        $historical_ids = [];

                        if ($USING_BOOTSTRAP) {
                            echo " <div class='container-fluid lbfdata'>\n";
                            if ($subtitle) {
                                // There is a group subtitle so show it.
                                $bs_cols = $CPR * intval(12 / $CPR);
                                echo "<div class='row mb-2'>";
                                echo "<div class='$BS_COL_CLASS-$bs_cols font-weight-bold text-primary'>" . text($subtitle) . "</div>";
                                echo "</div>\n";
                            }
                        } else {
                            echo " <table cellspacing='0' cellpadding='0' class='border-0 lbfdata'>\n";
                            if ($subtitle) {
                                // There is a group subtitle so show it.
                                echo "<tr><td class='font-weight-bold border-top-0 text-primary' colspan='" . attr($CPR) . "'>" . text($subtitle) . "</td></tr>\n";
                                echo "<tr><td class='font-weight-bold border-top-0' style='height:0.3125rem;' colspan='" . attr($CPR) . "'></td></tr>\n";
                            }

                            // Initialize historical data array and write date headers.
                            if ($formhistory > 0) {
                                echo " <tr>";
                                echo "<td colspan='" . attr($CPR) . "' class='font-weight-bold border-top-0 text-right'>";
                                if (empty($is_lbf)) {
                                    // Including actual date per IPPF request 2012-08-23.
                                    echo text(oeFormatShortDate(substr((string) $enrow['date'], 0, 10)));
                                    echo ' (' . xlt('Current') . ')';
                                }

                                echo "&nbsp;</td>\n";
                                $hres = sqlStatement(
                                    "SELECT f.form_id, fe.date " .
                                    "FROM forms AS f, form_encounter AS fe WHERE " .
                                    "f.pid = ? AND f.formdir = ? AND " .
                                    "f.form_id != ? AND f.deleted = 0 AND " .
                                    "fe.pid = f.pid AND fe.encounter = f.encounter " .
                                    "ORDER BY fe.date DESC, f.encounter DESC, f.date DESC " .
                                    "LIMIT ?",
                                    [$pid, $formname, $formid, $formhistory]
                                );
                                // For some readings like vitals there may be multiple forms per encounter.
                                // We sort these sensibly, however only the encounter date is shown here;
                                // at some point we may wish to show also the data entry date/time.
                                while ($hrow = sqlFetchArray($hres)) {
                                    echo "<td colspan='" . attr($CPR) . "' class='font-weight-bold border-top-0 text-right'>&nbsp;" .
                                        text(oeFormatShortDate(substr((string) $hrow['date'], 0, 10))) . "</td>\n";
                                    $historical_ids[$hrow['form_id']] = '';
                                }

                                echo " </tr>";
                            }
                        }
                    }

                    // Handle starting of a new row.
                    if (($titlecols > 0 && $cell_count >= $CPR) || $cell_count == 0 || $prepend_blank_row || $jump_new_row) {
                        lbf_new_end_row();

                        if ($USING_BOOTSTRAP) {
                            $tmp = 'form-row';
                            if ($prepend_blank_row) {
                                $tmp .= ' mt-3';
                            }
                            if (LayoutsUtils::isOption($edit_options, 'RS')) {
                                $tmp .= ' RS';
                            } elseif (LayoutsUtils::isOption($edit_options, 'RO')) {
                                $tmp .= ' RO';
                            }
                            echo "<div class='$tmp'>";
                        } else {
                            if ($prepend_blank_row) {
                                echo "<tr><td class='text border-top-0' colspan='" . attr($CPR) . "'>&nbsp;</td></tr>\n";
                            }
                            if (LayoutsUtils::isOption($edit_options, 'RS')) {
                                echo " <tr class='RS'>";
                            } elseif (LayoutsUtils::isOption($edit_options, 'RO')) {
                                echo " <tr class='RO'>";
                            } else {
                                echo " <tr>";
                            }
                        }
                        // Clear historical data string.
                        foreach ($historical_ids as $key => $dummy) {
                            $historical_ids[$key] = '';
                        }
                    }

                    if ($item_count == 0 && $titlecols == 0) {
                        $titlecols = 1;
                    }

                    // First item is on the "left-border"
                    $leftborder = true;

                    // Handle starting of a new label cell.
                    if ($titlecols > 0) {
                        lbf_new_end_cell();
                        $tmp = ' text-wrap';
                        if (LayoutsUtils::isOption($edit_options, 'SP')) {
                            $datacols = 0;
                            $titlecols = $CPR;
                            $tmp = '';
                        }
                        $tmp .= ($frow['uor'] == 2) ? ' required' : ' font-weight-bold';
                        if ($graphable) {
                            $tmp .= ' graph';
                        }
                        if ($USING_BOOTSTRAP) {
                            $bs_cols = $titlecols * intval(12 / $CPR);
                            echo "<div class='$BS_COL_CLASS-$bs_cols pt-1$tmp' ";
                            // This ID is used by action conditions and also show_graph().
                            echo "id='label_id_" . attr($field_id) . "'";
                            echo ">";
                        } else {
                            echo "<td class='border-top-0 align-top$tmp' colspan='" . attr($titlecols) . "'";
                            if ($cell_count > 0) {
                                echo " style='padding-left: 0.8125rem'";
                            }
                            // This ID is used by action conditions and also show_graph().
                            echo " id='label_id_" . attr($field_id) . "'";
                            echo ">";

                            foreach ($historical_ids as $key => $dummy) {
                                $historical_ids[$key] .= "<td colspan='" . attr($titlecols) . "' class='text border-top-0 align-top text-nowrap'>";
                            }
                        }
                        $cell_count += $titlecols;
                    }

                    ++$item_count;

                    // This gets a font-weight-bold class so removed strong
                    if ($frow['title']) {
                        $tmp = xl_layout_label($frow['title']);
                        echo text($tmp);
                        // Append colon only if label does not end with punctuation.
                        if (!str_contains('?!.,:-=', substr($tmp, -1, 1))) {
                            echo ':';
                        }
                    } else {
                        echo "&nbsp;";
                    }

                    // Note the labels are not repeated in the history columns.

                    // Handle starting of a new data cell.
                    if ($datacols > 0) {
                        lbf_new_end_cell();
                        $tmp = ' text';
                        if (LayoutsUtils::isOption($edit_options, 'DS')) {
                            $tmp .= ' RS';
                        } elseif (LayoutsUtils::isOption($edit_options, 'DO')) {
                            $tmp .= ' RO';
                        }
                        if ($USING_BOOTSTRAP) {
                            $bs_cols = $datacols * intval(12 / $CPR);
                            echo "<div class='$BS_COL_CLASS-$bs_cols pt-1$tmp' ";
                            // This ID is used by action conditions and also show_graph().
                            echo "id='value_id_" . attr($field_id) . "'";
                            echo ">";
                        } else {
                            echo "<td colspan='" . attr($datacols) . "' class='border-top-0 align-top$tmp'";
                            echo " id='value_id_" . attr($field_id) . "'";
                            if ($cell_count > 0) {
                                echo " style='padding-left: 0.4375rem'";
                            }
                            echo ">";
                            foreach ($historical_ids as $key => $dummy) {
                                $historical_ids[$key] .= "<td colspan='" . attr($datacols) . "' class='text border-top-0 align-top text-right'>";
                            }
                        }
                        $cell_count += $datacols;
                    }
                    ++$item_count;

                    // Skip current-value fields for the display-only case.
                    if (!$from_trend_form) {
                        if ($frow['edit_options'] == 'H') {
                            echo generate_display_field($frow, $currvalue);
                        } else {
                            $frow['smallform'] = ' form-control-sm mw-100';
                            if ($retainedDateText !== null) {
                                // Draw an empty date control, then put the refused text back as typed.
                                $dateFieldId = $field_id;
                                $dateText = $retainedDateText;
                                ob_start(static function (string $dateField) use ($dateFieldId, $dateText): string {
                                    $emptyValue = "id='form_" . attr($dateFieldId) . "' value=''";
                                    $emptyAt = strpos($dateField, $emptyValue);
                                    if ($emptyAt === false) {
                                        return $dateField;
                                    }
                                    return substr_replace($dateField, "id='form_" . attr($dateFieldId) . "' value='" . attr($dateText) . "'", $emptyAt, strlen($emptyValue));
                                });
                                generate_form_field($frow, '');
                                ob_end_flush();
                            } else {
                                generate_form_field($frow, $currvalue);
                            }
                        }
                    }

                    // Append to historical data of other dates for this item.
                    foreach ($historical_ids as $key => $dummy) {
                        $value = lbf_current_value($frow, $key, 0);
                        $historical_ids[$key] .= generate_display_field($frow, $value);
                    }
                }

                // Close all open groups.
                if ($group_table_active) {
                    lbf_new_end_row();
                    echo $USING_BOOTSTRAP ? " </div>\n" : " </table>\n";
                    $group_table_active = false;
                }
                while (strlen($group_levels)) {
                    $gname = $grparr[$group_levels]['grp_title'];
                    $group_levels = substr($group_levels, 0, -1); // remove last character
                    // No div for an empty group name.
                    if (strlen((string) $gname)) {
                        echo "</div>\n";
                    }
                }

                $display_style = $LBF_SECTION_DISPLAY_STYLE;

                // A refused clinical field skipped the fee sheet save. Show the lines
                // that were posted, so the next save still sends them.
                $keepPostedFeeSheet = ($layoutRuleRejected ?? false) === true && isset($fs) && $fs instanceof FeeSheet;
                if ($keepPostedFeeSheet) {
                    $postedRequest = \OpenEMR\Common\Http\CurrentRequest::get()->request->all();
                    $lbfRestorePostedFeeSheet($fs, $postedRequest['form_fs_bill'] ?? null, $postedRequest['form_fs_prod'] ?? null);
                    $postedPriceLevel = $postedRequest['form_fs_pricelevel'] ?? null;
                    if (is_string($postedPriceLevel) && $postedPriceLevel !== '') {
                        $fs->patient_pricelevel = $postedPriceLevel;
                    }
                }

                if (isset($LBF_SERVICES_SECTION) || isset($LBF_DIAGS_SECTION)) {
                    if (!$keepPostedFeeSheet) {
                        $fs->loadServiceItems();
                    }
                }

                if (isset($LBF_SERVICES_SECTION)) {
                    // Create the checkbox and div for the Services Section.
                    echo "<br /><span class='font-weight-bold'><input type='checkbox' name='form_cb_fs_services' value='1' " .
                        "onclick='return divclick(this, \"div_fs_services\");'";
                    if ($display_style === 'block') {
                        echo " checked";
                    }
                    echo " />&nbsp;<strong>" . xlt('Services') . "</strong></span>\n";
                    echo "<div id='div_fs_services' class='section' style='display:" . attr($display_style) . ";'>\n";
                    echo "<center>\n";

                    // If there are associated codes, generate a checkbox for each one.
                    if ($LBF_SERVICES_SECTION) {
                        echo "<table class='w-100' cellpadding='0' cellspacing='0'>\n";
                        $cols = 3;
                        $tdpct = (int)(100 / $cols);
                        $count = 0;
                        $relcodes = explode(';', (string) $LBF_SERVICES_SECTION);
                        foreach ($relcodes as $codestring) {
                            if ($codestring === '') {
                                continue;
                            }
                            $codes_esc = attr($codestring);
                            $cbval = $fs->genCodeSelectorValue($codestring);
                            if ($count % $cols == 0) {
                                if ($count) {
                                    echo " </tr>\n";
                                }
                                echo " <tr>\n";
                            }
                            echo "  <td class='border-top-0' width='" . attr($tdpct) . "%'>";
                            echo "<input type='checkbox' id='form_fs_services[$codes_esc]' " .
                                "onclick='fs_service_clicked(this)' value='" . attr($cbval) . "'";
                            if ($fs->code_is_in_fee_sheet) {
                                echo " checked";
                            }
                            [$codetype, $code] = explode(':', $codestring);
                            $title = lookup_code_descriptions($codestring);
                            $title = empty($title) ? $code : xl_list_label($title);
                            echo " />" . text($title);
                            echo "</td>\n";
                            ++$count;
                        }
                        if ($count) {
                            echo " </tr>\n";
                        }
                        echo "</table>\n";
                    }

                    // A row for Search, Add Package, Main Provider.
                    $ctype = OEGlobalsBag::getInstance()->get('ippf_specific') ? 'MA' : '';
                    echo "<p class='font-weight-bold'>";
                    echo "<input type='button' value='" . xla('Search Services') . "' onclick='sel_related(null," . attr_js($ctype) . ")' />&nbsp;&nbsp;\n";
                    $fscres = sqlStatement("SELECT * FROM fee_sheet_options ORDER BY fs_category, fs_option");
                    if (sqlNumRows($fscres)) {
                        $last_category = '';
                        echo "<select class='form-control' onchange='fs_package_selected(this)'>\n";
                        echo " <option value=''>" . xlt('Add Package') . "</option>\n";
                        while ($row = sqlFetchArray($fscres)) {
                            $fs_category = $row['fs_category'];
                            $fs_option = $row['fs_option'];
                            $fs_codes = $row['fs_codes'];
                            if ($fs_category !== $last_category) {
                                if ($last_category) {
                                    echo " </optgroup>\n";
                                }
                                echo " <optgroup label='" . xla(substr((string) $fs_category, 1)) . "'>\n";
                                $last_category = $fs_category;
                            }
                            echo " <option value='" . attr($fs_codes) . "'>" . xlt(substr((string) $fs_option, 1)) . "</option>\n";
                        }
                        if ($last_category) {
                            echo " </optgroup>\n";
                        }
                        echo "</select>&nbsp;&nbsp;\n";
                    }
                    $tmp_provider_id = $fs->provider_id ?: 0;
                    if (!$tmp_provider_id && $userauthorized) {
                        // Default to the logged-in user if they are a provider.
                        $tmp_provider_id = $session->get('authUserID');
                    }
                    echo xlt('Main Provider') . ": ";
                    echo "<select class='form-control' name='form_fs_provid'>";
                    echo FeeSheetHtml::genProviderOptionList(
                        ' ',
                        $tmp_provider_id
                    );
                    echo "</select>\n";
                    echo "\n";
                    echo "</p>\n";

                    // Generate a line for each service already in this FS.
                    echo "<table cellpadding='0' cellspacing='2' id='fs_services_table'>\n";
                    echo " <tr>\n";
                    echo "  <td class='border-top-0 font-weight-bold' colspan='2'>" . xlt('Services Provided') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold'>" . xlt('Provider') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Price') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Delete') . "</td>\n";
                    echo " </tr>\n";
                    foreach ($fs->serviceitems as $lino => $li) {
                        // Skip diagnoses; those would be in the Diagnoses section below.
                        if ($code_types[$li['codetype']]['diag']) {
                            continue;
                        }
                        echo " <tr>\n";
                        echo "  <td class='border-top-0 text'>" . text($li['code']) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text'>" . text($li['code_text']) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text'>" .
                            $fs->genProviderSelect(
                                "form_fs_bill[$lino][provid]",
                                '-- ' . xl("Default") . ' --',
                                $li['provid']
                            ) .
                            "  &nbsp;</td>\n";
                        echo "  <td class='border-top-0 text text-right'>" . text(oeFormatMoney($li['price'])) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text text-right'>\n" .
                            "   <input type='checkbox' name='form_fs_bill[" . attr($lino) . "][del]' " .
                            "value='1'" . ($li['del'] ? " checked" : "") . " />\n";
                        foreach ($li['hidden'] as $hname => $hvalue) {
                            echo "   <input type='hidden' name='form_fs_bill[" . attr($lino) . "][" . attr($hname) . "]' value='" . attr($hvalue) . "' />\n";
                        }
                        echo "  </td>\n";
                        echo " </tr>\n";
                    }
                    echo "</table>\n";
                    echo "</center>\n";
                    echo "</div>\n";
                } // End Services Section

                if (isset($LBF_PRODUCTS_SECTION)) {
                    // Create the checkbox and div for the Products Section.
                    echo "<br /><span class='font-weight-bold'><input type='checkbox' name='form_cb_fs_products' value='1' " .
                        "onclick='return divclick(this, \"div_fs_products\");'";
                    if ($display_style === 'block') {
                        echo " checked";
                    }
                    echo " />&nbsp;<strong>" . xlt('Products') . "</strong></span>\n";
                    echo "<div id='div_fs_products' class='section' style='display:" . attr($display_style) . ";'>\n";
                    echo "<center>\n";

                    // If there are associated codes, generate a checkbox for each one.
                    if ($LBF_PRODUCTS_SECTION) {
                        echo "<table class='w-100' cellpadding='0' cellspacing='0'>\n";
                        $cols = 3;
                        $tdpct = (int)(100 / $cols);
                        $count = 0;
                        $relcodes = explode(';', (string) $LBF_PRODUCTS_SECTION);
                        foreach ($relcodes as $codestring) {
                            if ($codestring === '') {
                                continue;
                            }
                            $codes_esc = attr($codestring);
                            $cbval = $fs->genCodeSelectorValue($codestring);
                            if ($count % $cols == 0) {
                                if ($count) {
                                    echo " </tr>\n";
                                }
                                echo " <tr>\n";
                            }
                            echo "  <td class='border-top-0' width='" . attr($tdpct) . "%'>";
                            echo "<input type='checkbox' id='form_fs_products[$codes_esc]' " .
                                "onclick='fs_product_clicked(this)' value='" . attr($cbval) . "'";
                            if ($fs->code_is_in_fee_sheet) {
                                echo " checked";
                            }
                            [$codetype, $code] = explode(':', $codestring);
                            $crow = sqlQuery(
                                "SELECT name FROM drugs WHERE " .
                                "drug_id = ? ORDER BY drug_id LIMIT 1",
                                [$code]
                            );
                            $title = empty($crow['name']) ? $code : xl_list_label($crow['name']);
                            echo " />" . text($title);
                            echo "</td>\n";
                            ++$count;
                        }
                        if ($count) {
                            echo " </tr>\n";
                        }
                        echo "</table>\n";
                    }

                    // A row for Search
                    $ctype = OEGlobalsBag::getInstance()->get('ippf_specific') ? 'MA' : '';
                    echo "<p class='font-weight-bold'>";
                    echo "<input type='button' value='" . xla('Search Products') . "' onclick='sel_related(null,\"PROD\")' />&nbsp;&nbsp;";
                    echo "</p>\n";

                    // Generate a line for each product already in this FS.
                    echo "<table cellpadding='0' cellspacing='2' id='fs_products_table'>\n";
                    echo " <tr>\n";
                    echo "  <td class='border-top-0 font-weight-bold'>" . xlt('Products Provided') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold'>" . xlt('Warehouse') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Quantity') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Price') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Delete') . "</td>\n";
                    echo " </tr>\n";
                    if (!$keepPostedFeeSheet) {
                        $fs->loadProductItems();
                    }
                    foreach ($fs->productitems as $lino => $li) {
                        echo " <tr>\n";
                        echo "  <td class='border-top-0 text'>" . text($li['code_text']) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text'>" .
                            $fs->genWarehouseSelect("form_fs_prod[$lino][warehouse]", '', $li['warehouse'], false, $li['hidden']['drug_id'], true) .
                            "  &nbsp;</td>\n";
                        echo "  <td class='border-top-0 text text-right'>" .
                            "<input class='form-control' type='text' name='form_fs_prod[" . attr($lino) . "][units]' size='3' value='" . attr($li['units']) . "' />" .
                            "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text text-right'>" . text(oeFormatMoney($li['price'])) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text text-right'>\n" .
                            "   <input type='checkbox' name='form_fs_prod[" . attr($lino) . "][del]' " .
                            "value='1'" . ($li['del'] ? " checked" : "") . " />\n";
                        foreach ($li['hidden'] as $hname => $hvalue) {
                            echo "   <input type='hidden' name='form_fs_prod[" . attr($lino) . "][" . attr($hname) . "]' value='" . attr($hvalue) . "' />\n";
                        }
                        echo "  </td>\n";
                        echo " </tr>\n";
                    }
                    echo "</table>\n";
                    echo "</center>\n";
                    echo "</div>\n";
                } // End Products Section

                if (isset($LBF_DIAGS_SECTION)) {
                    // Create the checkbox and div for the Diagnoses Section.
                    echo "<br /><span class='font-weight-bold'><input type='checkbox' name='form_cb_fs_diags' value='1' " .
                        "onclick='return divclick(this, \"div_fs_diags\");'";
                    if ($display_style === 'block') {
                        echo " checked";
                    }
                    echo " />&nbsp;<b>" . xlt('Diagnoses') . "</b></span>\n";
                    echo "<div id='div_fs_diags' class='section' style='display:" . attr($display_style) . ";'>\n";
                    echo "<center>\n";

                    // If there are associated codes, generate a checkbox for each one.
                    if ($LBF_DIAGS_SECTION) {
                        echo "<table class='w-100' cellpadding='0' cellspacing='0'>\n";
                        $cols = 3;
                        $tdpct = (int)(100 / $cols);
                        $count = 0;
                        $relcodes = explode(';', (string) $LBF_DIAGS_SECTION);
                        foreach ($relcodes as $codestring) {
                            if ($codestring === '') {
                                continue;
                            }
                            $codes_esc = attr($codestring);
                            $cbval = $fs->genCodeSelectorValue($codestring);
                            if ($count % $cols == 0) {
                                if ($count) {
                                    echo " </tr>\n";
                                }
                                echo " <tr>\n";
                            }
                            echo "  <td class='border-top-0' width='" . attr($tdpct) . "%'>";
                            echo "<input type='checkbox' id='form_fs_diags[$codes_esc]' " .
                                "onclick='fs_diag_clicked(this)' value='" . attr($cbval) . "'";
                            if ($fs->code_is_in_fee_sheet) {
                                echo " checked";
                            }
                            [$codetype, $code] = explode(':', $codestring);
                            $title = lookup_code_descriptions($codestring);
                            $title = empty($title) ? $code : xl_list_label($title);
                            echo " />" . text($title);
                            echo "</td>\n";
                            ++$count;
                        }
                        if ($count) {
                            echo " </tr>\n";
                        }
                        echo "</table>\n";
                    }

                    // A row for Search.
                    $ctype = (new CodeTypesService())->collectCodeTypes('diagnosis', 'csv');
                    echo "<p class='font-weight-bold'>";
                    echo "<input type='button' class='btn btn-primary' value='" . xla('Search Diagnoses') . "' onclick='sel_related(null," . attr_js($ctype) . ")' />";
                    echo "</p>\n";

                    // Generate a line for each diagnosis already in this FS.
                    echo "<table cellpadding='0' cellspacing='2' id='fs_diags_table'>\n";
                    echo " <tr>\n";
                    echo "  <td class='border-top-0 font-weight-bold' colspan='2'>" . xlt('Diagnosis') . "&nbsp;</td>\n";
                    echo "  <td class='border-top-0 font-weight-bold text-right'>" . xlt('Delete') . "</td>\n";
                    echo " </tr>\n";
                    // Start from 1000 to avoid collisions caused by sharing form_fs_bill[]  with services.
                    // Keep track of only diagnoses to avoid gaps and thus potential collisions with newly added diagnoses.
                    $lino = 1000;
                    foreach ($fs->serviceitems as $li) {
                        // Skip anything that is not a diagnosis; those are in the Services section above.
                        if (!$code_types[$li['codetype']]['diag']) {
                            continue;
                        }
                        echo " <tr>\n";
                        echo "  <td class='border-top-0 text'>" . text($li['code']) . "&nbsp;</td>\n";
                        echo "  <td class='border-top-0 text'>" . text($li['code_text']) . "&nbsp;</td>\n";
                        // The Diagnoses section shares the form_fs_bill array with the Services section.
                        echo "  <td class='border-top-0 text text-right'>\n" .
                            "   <input type='checkbox' name='form_fs_bill[" . attr($lino) . "][del]' " .
                            "value='1'" . ($li['del'] ? " checked" : "") . " />\n";
                        foreach ($li['hidden'] as $hname => $hvalue) {
                            echo "   <input type='hidden' name='form_fs_bill[" . attr($lino) . "][" . attr($hname) . "]' value='" . attr($hvalue) . "' />\n";
                        }
                        echo "  </td>\n";
                        echo " </tr>\n";
                        $lino += 1;
                    }
                    echo "</table>\n";
                    echo "</center>\n";
                    echo "</div>\n";
                } // End Diagnoses Section

                if ($LBF_REFERRALS_SECTION) {
                    // Create the checkbox and div for the Referrals Section.
                    echo "<br /><span class='bold'><input type='checkbox' name='form_cb_referrals' value='1' " .
                        "onclick='return divclick(this, \"div_referrals\");'";
                    if ($display_style === 'block') {
                        echo " checked";
                    }
                    echo " />&nbsp;<b>" . xlt('Referrals') . "</b></span>\n";
                    echo "<div id='div_referrals' class='section' style='display:" . attr($display_style) . ";'>\n";
                    echo "<center>\n";

                    // Generate a table row for each referral in the visit.
                    echo "<table cellpadding='0' cellspacing='5' id='referrals_table'>\n";
                    echo " <tr>\n";
                    echo "  <td class='bold'>" . xlt('Date') . "&nbsp;</td>\n";
                    echo "  <td class='bold'>" . xlt('Type') . "&nbsp;</td>\n";
                    echo "  <td class='bold'>" . xlt('Reason') . "&nbsp;</td>\n";
                    echo "  <td class='bold'>" . xlt('Referred To') . "&nbsp;</td>\n";
                    echo "  <td class='bold'>" . xlt('Requested Service') . "</td>\n";
                    echo " </tr>\n";

                    $refres = sqlStatement(
                        "SELECT f.form_id, " .
                        "d1.field_value AS refer_external, " .
                        "d2.field_value AS body, " .
                        "lo.title AS refer_type, " .
                        "ut.organization, " .
                        "CONCAT(ut.fname,' ', ut.lname) AS referto_name, " .
                        "d4.field_value AS refer_related_code, " .
                        "d5.field_value AS refer_date " .
                        "FROM forms AS f " .
                        "LEFT JOIN lbf_data AS d1 ON d1.form_id = f.form_id AND d1.field_id = 'refer_external' " .
                        "LEFT JOIN list_options AS lo ON list_id = 'reftype' and option_id = d1.field_value " .
                        "LEFT JOIN lbf_data AS d2 ON d2.form_id = f.form_id AND d2.field_id = 'body' " .
                        "LEFT JOIN lbf_data AS d3 ON d3.form_id = f.form_id AND d3.field_id = 'refer_to' " .
                        "LEFT JOIN users AS ut ON ut.id = d3.field_value " .
                        "LEFT JOIN lbf_data AS d4 ON d4.form_id = f.form_id AND d4.field_id = 'refer_related_code' " .
                        "LEFT JOIN lbf_data AS d5 ON d5.form_id = f.form_id AND d5.field_id = 'refer_date' " .
                        "WHERE " .
                        "f.pid = ? AND f.encounter = ? AND f.formdir = 'LBFref' AND f.deleted = 0 " .
                        "ORDER BY refer_date, f.form_id",
                        [$pid, $encounter]
                    );

                    while ($refrow = sqlFetchArray($refres)) {
                        $svcstring = '';
                        if (!empty($refrow['refer_related_code'])) {
                            // Get referred services.
                            $relcodes = explode(';', (string) $refrow['refer_related_code']);
                            foreach ($relcodes as $codestring) {
                                if ($codestring === '') {
                                    continue;
                                }
                                [$codetype, $code] = explode(':', $codestring);
                                $rrow = sqlQuery(
                                    "SELECT code_text FROM codes WHERE " .
                                    "code_type = ? AND code = ? " .
                                    "ORDER BY active DESC, id ASC LIMIT 1",
                                    [$code_types[$codetype]['id'], $code]
                                );
                                $code_text = empty($rrow['code_text']) ? '' : $rrow['code_text'];
                                if ($svcstring) {
                                    $svcstring .= '<br />';
                                }
                                $svcstring .= text("$code: $code_text");
                            }
                        }
                        echo " <tr style='cursor:pointer;cursor:hand' " .
                            "onclick=\"openLBFEncounterForm('LBFref', 'Referral', " .
                            attr_js($refrow['form_id']) . ")\">\n";
                        echo "  <td class='text linkcolor'>" . text(oeFormatShortDate($refrow['refer_date'])) . "&nbsp;</td>\n";
                        echo "  <td class='text linkcolor'>" . text($refrow['refer_type']) . "&nbsp;</td>\n";
                        echo "  <td class='text linkcolor'>" . text($refrow['body']) . "&nbsp;</td>\n";
                        echo "  <td class='text linkcolor'>" . text($refrow['organization'] ?: $refrow['referto_name']) . "&nbsp;</td>\n";
                        echo "  <td class='text linkcolor'>" . $svcstring . "&nbsp;</td>\n";
                        echo " </tr>\n";
                    }

                    echo " <tr style='cursor:pointer;cursor:hand' onclick=\"openLBFNewForm('LBFref', 'Referral')\">\n";
                    echo "  <td class='bold linkcolor' colspan='5'>" . xlt('Create New Referral') . "</td>\n";
                    echo " </tr>\n";
                    echo "</table>\n";
                    echo "</center>\n";
                    echo "</div>\n";
                } // End Referrals Section

                ?>
                <br />
                <div class='row'>
                    <div class='col-12'>
                        <div class="btn-group">
                            <?php
                            if (!$from_trend_form && !$from_lbf_edit && $is_core) {
                                // Generate price level selector if we are doing services or products.
                                if (isset($LBF_SERVICES_SECTION) || isset($LBF_PRODUCTS_SECTION)) {
                                    echo xlt('Price Level') . ": ";
                                    echo $fs->generatePriceLevelSelector('form_fs_pricelevel');
                                    echo "&nbsp;&nbsp;";
                                }
                                ?>
                                <button type="submit" class="btn btn-primary btn-save" name="bn_save"
                                    onclick='submitButtonName = this.name;'
                                    value="<?php echo xla('Save'); ?>">
                                    <?php echo xlt('Save'); ?>
                                </button>

                                <button type='submit' class="btn btn-secondary" name='bn_save_continue'
                                    onclick='submitButtonName = this.name;'
                                    value='<?php echo xla('Save and Continue') ?>'>
                                    <?php echo xlt('Save and Continue'); ?>
                                </button>

                                <?php if ($LBF_ENABLE_SAVE_CLOSE) { ?>
                                    <button type='submit' class="btn btn-secondary" name='bn_save_close'
                                        onclick='submitButtonName = this.name;'
                                        value='<?php echo xla('Save and Close Visit') ?>'>
                                        <?php echo xlt('Save and Close Visit'); ?>
                                    </button>
                                <?php } ?>

                                <?php
                                if (!$from_issue_form) {
                                    ?>
                                    <button type='submit' class="btn btn-secondary" name='bn_save_print'
                                        onclick='submitButtonName = this.name;'
                                        value='<?php echo xla('Save and Print') ?>'>
                                        <?php echo xlt('Save and Print'); ?>
                                    </button>
                                    <?php
                                    if (function_exists($formname . '_additional_buttons')) {
                                        // Allow the plug-in to insert more action buttons here.
                                        ($formname . '_additional_buttons')();
                                    }

                                    if ($form_is_graphable) {
                                        ?>
                                        <button type='button' class="btn btn-secondary btn-graph"
                                            onclick="top.restoreSession();location=<?php echo attr_js('../../patient_file/encounter/trend_form.php?' . QueryString::buildUntyped(['formname' => $formname])); ?>">
                                            <?php echo xlt('Show Graph') ?>
                                        </button>
                                        &nbsp;
                                        <?php
                                    } // end form is graphable
                                    ?>
                                    <button type='button' class="btn btn-secondary btn-cancel" onclick="verifyCancel()">
                                        <?php echo xlt('Cancel'); ?>
                                    </button>
                                    <?php
                                } // end not from issue form
                                ?>
                                <?php
                            } elseif (!$from_lbf_edit && $is_core) { // $from_trend_form is true but lbf edit doesn't want button
                                ?>
                                <button type='button' class="btn btn-secondary btn-back" onclick='window.history.back();'>
                                    <?php echo xlt('Back') ?>
                                </button>
                                <?php
                            } // end from trend form
                            ?>
                        </div>
                    </div>
                </div>
                <hr>

                <?php if (!$from_trend_form) { // end row and container divs ?>
                    <p style='text-align:center' class='small'>
                        <?php echo text(xl('Rev.') . ' ' . substr($grp_last_update ?? '', 0, 10)); ?>
                    </p>

                <?php } ?>

                <input type='hidden' name='from_issue_form' value='<?php echo attr($from_issue_form); ?>' />
                <?php if (!$is_core) {
                    echo '<input type="hidden" name="csrf_token_form" value="' . CsrfUtils::collectCsrfToken($session) . '" />';
                    echo "\n<input type='hidden' name='bn_save_continue' value='set' />\n";
                } ?>

                <!-- include support for the list-add selectbox feature -->
                <?php require OEGlobalsBag::getInstance()->getProjectDir() . "/library/options_listadd.inc.php"; ?>

                <script>
                    // Array of action conditions for the checkSkipConditions() function.
                    var skipArray = [
                        <?php echo $condition_str; ?>
                    ];

                    <?php echo $date_init; ?>
                    <?php
                    if (function_exists($formname . '_javascript_onload')) {
                        ($formname . '_javascript_onload')();
                    }

                    if ($alertmsg) {
                        echo "alert(" . js_escape($alertmsg) . ");\n";
                    }
                    ?>
                    /*
                    * Setup channel with portal
                    * Mainly for form submission from remote for now.
                    * umm you never know!
                    * */
                    <?php if (empty($is_core)) { ?>
                    $(function () {
                        window.addEventListener("message", (e) => {
                            if (event.origin !== window.location.origin) {
                                signerAlertMsg(<?php echo xlj("Request is not same origin!") ?>, 15000);
                                return false;
                            }
                            if (e.data.submitForm === true) {
                                let pass = validate(document.forms[0], false);
                                if (pass) {
                                    signerAlertMsg(<?php echo xlj("Working on request.") ?>, 5000, 'info');
                                    e.preventDefault();
                                    document.forms[0].submit();
                                } else {
                                    signerAlertMsg(<?php echo xlj("Form validation failed. Fix any errors and resubmit.") ?>);
                                    parent.postMessage({lbfRefused: true}, window.location.origin); return false;
                                }
                            } else if (e.data.submitForm === 'history') {
                                e.preventDefault();
                                let portal_form_pid = Number(<?php echo js_escape($portal_form_pid); ?>);
                                if (portal_form_pid) {
                                    signerAlertMsg(<?php echo xlj("Charting History.") ?>, 5000, 'info');
                                } else {
                                    signerAlertMsg(<?php echo xlj("Sorry. Can not update history.") ?>, 8000, 'danger');
                                    return false;
                                }
                                top.restoreSession();
                                document.forms[0].action = "<?php echo $rootdir; ?>/patient_file/history/history_save.php?requestPid=" + encodeURIComponent(portal_form_pid);
                                document.forms[0].onsubmit = "";
                                document.forms[0].submit();
                            }
                        });
                    });
                    <?php }
                    if (empty($is_core) && !empty(\OpenEMR\Common\Http\CurrentRequest::get()->request->all()['bn_save_continue']) && (!$alertmsg || $formid || ($layoutRuleRejected ?? false) === true)) { ?>
                    /* post event to portal with current formid; a refused save still sends its id so a retry reuses it */
                    parent.postMessage({formid:<?php echo attr($formid) . (($layoutRuleRejected ?? false) === true ? ', lbfRefused: true' : ''); ?>}, window.location.origin);
                    <?php } ?>
                </script>

            </div>
        </div>
        </form>
    </div><!-- end container -->
</body>
</html>
