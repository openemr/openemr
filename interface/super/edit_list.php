<?php

/**
 * Administration Lists Module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Robert Down <robertdown@live.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2007-2022 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2017-2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2022-2023 Robert Down <robertdown@live.com>
 * @copyright Copyright (c) 2017-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once("../../custom/code_types.inc.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\Billing\HcpcsDrugDefaults;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Lists\IssueTypeRegistry;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Configuration\ListOptionsSavedEvent;
use OpenEMR\Services\Configuration\ConfigurationChangeNotifier;
use OpenEMR\Services\Configuration\ConfigurationSnapshotRepository;
use OpenEMR\Services\PatientFinder\PatientFinderColumnList;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$language_choice = $session->get('language_choice');
if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
}

// Below allows the list to default to the first item on the list
//   when list_id is blank.
$blank_list_id = '';
if (empty($_REQUEST['list_id'] ?? null) && empty($_REQUEST['list_id_container'] ?? null)) {
    $list_id = 'language';
    $blank_list_id = true;
} else {
    $list_id = (string) $_REQUEST['list_id'];
}

// Check authorization.
$thisauth = AclMain::aclCheckCore('admin', 'super');
if (!$thisauth) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/super: List Editor", xl("List Editor"));
}

// Compute a current checksum of the data from the database for the given list.
//
function listChecksum($list_id)
{
    if ($list_id == 'feesheet') {
        $row = sqlQuery(
            "SELECT BIT_XOR(CRC32(CONCAT_WS(',', " .
            "fs_category, fs_option, fs_codes" .
            "))) AS checksum FROM fee_sheet_options"
        );
    } elseif ($list_id == 'code_types') {
        $row = sqlQuery(
            "SELECT BIT_XOR(CRC32(CONCAT_WS(',', " .
            "ct_key, ct_id, ct_seq, ct_mod, ct_just, ct_mask, ct_fee, ct_rel, ct_nofs, ct_diag" .
            "))) AS checksum FROM code_types"
        );
    } else {
        $row = sqlQuery(
            "SELECT BIT_XOR(CRC32(CONCAT_WS(',', " .
            "list_id, option_id, title, seq, is_default, option_value, mapping, notes" .
            "))) AS checksum FROM list_options WHERE " .
            "list_id = ?",
            [$list_id]
        );
    }
    return (0 + $row['checksum']);
}

$alertmsg = '';

if (isset($_POST['form_checksum']) && $_POST['formaction'] == 'save') {
    if ($_POST['form_checksum'] != listChecksum($list_id)) {
        $alertmsg = xl('Save rejected because someone else has changed this list. Please try again.');
    }
}

//Limit variables for filter
$records_per_page = 40;
$list_from = (isset($_REQUEST["list_from"]) ? intval($_REQUEST["list_from"]) : 1);
$list_to = (isset($_REQUEST["list_to"]) ? intval($_REQUEST["list_to"]) : 0);

// Modules may listen for saved lists; the rows are read only when one does.
$configurationNotifier = ConfigurationChangeNotifier::forLegacyRequest($session);
$configurationSnapshots = new ConfigurationSnapshotRepository();
$listSavesListened = $configurationNotifier->isListening(ListOptionsSavedEvent::EVENT_NAME);

// If we are saving, then save.
if ((($_POST['formaction'] ?? '') == 'save') && $list_id && $alertmsg == '') {
    $listRowsBefore = [];
    $listRowsAfter = [];
    // The rows are read and written in one transaction, and the first read locks
    // the list's rows, so a competing save of the list waits for this one and each
    // request reports only its own changes. The event is sent after commit.
    QueryUtils::inTransaction(function () use ($list_id, $listSavesListened, $configurationSnapshots, &$listRowsBefore, &$listRowsAfter): void {
        if ($listSavesListened) {
            $listRowsBefore = $configurationSnapshots->listOptions($list_id, lockForSave: true);
        }
        $opt = $_POST['opt'];
        if ($list_id == 'feesheet') {
            // special case for the feesheet list
            sqlStatement("DELETE FROM fee_sheet_options");
            for ($lino = 1; isset($opt["$lino"]['category']); ++$lino) {
                $iter = $opt["$lino"];
                $category = trim((string) $iter['category']);
                $option = trim((string) $iter['option']);
                $codes = trim((string) $iter['codes']);
                if (strlen($category) > 0 && strlen($option) > 0) {
                    sqlStatement("INSERT INTO fee_sheet_options ( " .
                        "fs_category, fs_option, fs_codes " .
                        ") VALUES ( ?,?,? )", [$category, $option, $codes]);
                }
            }
        } elseif ($list_id == 'code_types') {
            // special case for code types
            sqlStatement("DELETE FROM code_types");
            for ($lino = 1; isset($opt["$lino"]['ct_key']); ++$lino) {
                $iter = $opt["$lino"];
                $ct_key = trim((string) $iter['ct_key']);
                $ct_id = (int)trim((string) $iter['ct_id']);
                $ct_seq = (int)trim((string) $iter['ct_seq']);
                $ct_mod = (int)trim((string) $iter['ct_mod']);
                $ct_just = trim((string) $iter['ct_just']);
                $ct_mask = trim((string) $iter['ct_mask']);
                $ct_fee = empty($iter['ct_fee']) ? 0 : 1;
                $ct_rel = empty($iter['ct_rel']) ? 0 : 1;
                $ct_nofs = empty($iter['ct_nofs']) ? 0 : 1;
                $ct_diag = empty($iter['ct_diag']) ? 0 : 1;
                $ct_active = empty($iter['ct_active']) ? 0 : 1;
                $ct_label = trim((string) $iter['ct_label']);
                $ct_external = (int)trim((string) $iter['ct_external']);
                $ct_claim = empty($iter['ct_claim']) ? 0 : 1;
                $ct_proc = empty($iter['ct_proc']) ? 0 : 1;
                $ct_term = empty($iter['ct_term']) ? 0 : 1;
                $ct_problem = empty($iter['ct_problem']) ? 0 : 1;
                $ct_drug = empty($iter['ct_drug']) ? 0 : 1;
                if (strlen($ct_key) > 0 && $ct_id > 0) {
                    sqlStatement(
                        "INSERT INTO code_types ( " .
                        "ct_key, ct_id, ct_seq, ct_mod, ct_just, ct_mask, ct_fee, ct_rel, ct_nofs, ct_diag, ct_active, ct_label, ct_external, ct_claim, ct_proc, ct_term, ct_problem, ct_drug " .
                        ") VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [
                            $ct_key,
                            $ct_id,
                            $ct_seq,
                            $ct_mod,
                            $ct_just,
                            $ct_mask,
                            $ct_fee,
                            $ct_rel,
                            $ct_nofs,
                            $ct_diag,
                            $ct_active,
                            $ct_label,
                            $ct_external,
                            $ct_claim,
                            $ct_proc,
                            $ct_term,
                            $ct_problem,
                            $ct_drug
                        ]
                    );
                }
            }
        } elseif ($list_id == 'issue_types') {
            // special case for issue_types
            sqlStatement("DELETE FROM issue_types");
            for ($lino = 1; isset($opt["$lino"]['category']); ++$lino) {
                $iter = $opt["$lino"];
                $it_category = trim((string) $iter['category']);
                $it_type = trim((string) $iter['type']);
                if ((strlen($it_category) > 0) && (strlen($it_type) > 0)) {
                    sqlStatement("INSERT INTO issue_types (" .
                        "`active`,`category`,`ordering`, `type`, `plural`, `singular`, `abbreviation`, `style`, " .
                        "`force_show`, `aco_spec`) VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
                        trim((string) $iter['active']),
                        $it_category,
                        trim((string) $iter['ordering']),
                        $it_type,
                        trim((string) $iter['plural']),
                        trim((string) $iter['singular']),
                        trim((string) $iter['abbreviation']),
                        trim((string) $iter['style']),
                        trim((string) $iter['force_show']),
                        trim((string) $iter['aco_spec']),
                    ]);
                }
            }
        } else {
            // all other lists
            //
            // collect the option toggle if using the 'immunizations' list
            $ok_map_cvx_codes = 0;
            if ($list_id == 'immunizations') {
                $ok_map_cvx_codes = $_POST['ok_map_cvx_codes'] ?? 0;
            }

            for ($lino = 1; isset($opt["$lino"]['id']); ++$lino) {
                $iter = $opt["$lino"];
                $value = empty($iter['value']) ? 0 : (trim((string) $iter['value']));
                $id = trim((string) $iter['id']);
                $real_id = trim((string) $iter['real_id']);

                if (strlen($real_id) > 0 || strlen($id) > 0) {
                    // Special processing for the immunizations list
                    // Map the entered cvx codes into the immunizations table cvx_code
                    // Ensure the following conditions are met to do this:
                    //   $list_id == 'immunizations'
                    //   $value is an integer and greater than 0
                    //   $id is set, not empty and not equal to 0
                    //    (note that all these filters are important. Not allowing $id
                    //     of zero here is extremely important; never remove this conditional
                    //     or you risk corrupting your current immunizations database entries)
                    //   $ok_map_cvx_codes is equal to 1
                    if (
                        $list_id == 'immunizations' &&
                        is_int($value) &&
                        $value > 0 &&
                        isset($id) &&
                        !empty($id) &&
                        $id != 0 &&
                        $ok_map_cvx_codes == 1
                    ) {
                        sqlStatement("UPDATE `immunizations` " .
                            "SET `cvx_code`= ? " .
                            "WHERE `immunization_id`= ? ", [$value, $id]);
                    }

                    // Force List Based Form names to start with LBF.
                    if ($list_id == 'lbfnames' && !str_starts_with($id, 'LBF')) {
                        $id = "LBF$id";
                        $real_id = "LBF$real_id";
                    }

                    // Force Transaction Form names to start with LBT.
                    if ($list_id == 'transactions' && !str_starts_with($id, 'LBT')) {
                        $id = "LBT$id";
                        $real_id = "LBT$real_id";
                    }

                    if ($list_id == 'apptstat' || $list_id == 'groupstat') {
                        $notes = trim((string) $iter['apptstat_color']) . '|' . trim((string) $iter['apptstat_timealert']);
                    } else {
                        $notes = trim($iter['notes'] ?? '');
                    }

                    if (preg_match("/Eye_QP_/", $list_id)) {
                        if (preg_match("/^[BLR]/", $id)) {
                            $stuff = explode("_", $id)[0];
                            $iter['mapping'] = substr($stuff, 1);
                            $iter['subtype'] = substr($stuff, 0, 1);
                        } else {
                            $stuff = explode("_", $id)[0];
                            $iter['mapping'] = substr($stuff, 2);
                            $iter['subtype'] = substr($stuff, 0, 2);
                        }
                    }

                    // Delete the list item
                    sqlStatement("DELETE FROM list_options WHERE list_id = ? AND option_id = ?", [$list_id, $real_id]);
                    if (strlen($id) <= 0 && strlen(trim((string) $iter['title'])) <= 0 && empty($id) && empty($iter['title'])) {
                        continue;
                    }
                    // Insert the list item
                    sqlStatement(
                        "INSERT INTO list_options ( " .
                        "list_id, option_id, title, seq, is_default, option_value, mapping, notes, codes, toggle_setting_1, toggle_setting_2, activity, subtype " .
                        ") VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [
                            $list_id,
                            $id,
                            trim((string) $iter['title']),
                            trim((string) $iter['seq']),
                            trim($iter['default'] ?? 0),
                            $value,
                            trim($iter['mapping'] ?? ''),
                            $notes,
                            trim((string) $iter['codes']),
                            trim($iter['toggle_setting_1'] ?? 0),
                            trim($iter['toggle_setting_2'] ?? 0),
                            trim($iter['activity'] ?? 0),
                            trim($iter['subtype'] ?? '')
                        ]
                    );
                }
            }
        }
        if ($listSavesListened) {
            $listRowsAfter = $configurationSnapshots->listOptions($list_id);
        }
    });
    EventAuditLogger::getInstance()->newEvent(
        "edit_list",
        $session->get('authUser'),
        $session->get('authProvider'),
        1,
        "List = $list_id"
    );
    if ($listSavesListened) {
        $configurationNotifier->listOptionsSaved($list_id, $listRowsBefore, $listRowsAfter);
    }
} elseif (!empty($_POST['formaction']) && ($_POST['formaction'] == 'addlist')) {
    // make a new list ID from the new list name
    $newlistID = $_POST['newlistname'];
    $newlistID = preg_replace("/\W/", "_", (string) $newlistID);

    // determine the position of this new list
    $row = sqlQuery("SELECT max(seq) AS maxseq FROM list_options WHERE list_id= 'lists'");
    $dup_cnt = sqlQuery("SELECT count(seq) as validate FROM list_options WHERE list_id= 'lists' AND option_id = ?", [$newlistID])['validate'];
    $listRowsBefore = [];
    $listRowsAfter = null;
    if ((int)$dup_cnt === 0) {
        // add the new list to the list-of-lists, reading the list of lists around
        // the insert in the same transaction (see the save above)
        QueryUtils::inTransaction(function () use ($newlistID, $row, $listSavesListened, $configurationSnapshots, &$listRowsBefore, &$listRowsAfter): void {
            if ($listSavesListened) {
                $listRowsBefore = $configurationSnapshots->listOptions('lists', lockForSave: true);
            }
            sqlStatement("INSERT INTO list_options ( " .
                "list_id, option_id, title, seq, is_default, option_value " .
                ") VALUES ( 'lists', ?, ?, ?, '1', '0')", [$newlistID, $_POST['newlistname'], ($row['maxseq'] + 1)]);
            if ($listSavesListened) {
                $listRowsAfter = $configurationSnapshots->listOptions('lists');
            }
        });
        $list_id = $newlistID;
    } else {
        // send error and continue.
        $rawNewListName = $_POST['newlistname'] ?? null;
        $newlistname = is_string($rawNewListName) ? $rawNewListName : '';
        echo "<script>let error=" . xlj("The new list") . " + ' [' + " . js_escape($newlistname) . " + '] ' + " . xlj("already exists! Please try again.") . ";</script>";
    }
    EventAuditLogger::getInstance()->newEvent(
        "add_list",
        $session->get('authUser'),
        $session->get('authProvider'),
        1,
        "List = $newlistID"
    );
    // After the audit entry, so a listener that throws can't skip it.
    if ($listRowsAfter !== null) {
        $configurationNotifier->listOptionsSaved('lists', $listRowsBefore, $listRowsAfter);
    }
} elseif (!empty($_POST['formaction']) && ($_POST['formaction'] == 'deletelist')) {
    $deletedListId = CurrentRequest::get()->request->getString('list_id');
    $deletedListRowsBefore = [];
    $listsRowsBefore = [];
    $listsRowsAfter = [];
    // read and delete in one transaction (see the save above)
    QueryUtils::inTransaction(function () use ($deletedListId, $listSavesListened, $configurationSnapshots, &$deletedListRowsBefore, &$listsRowsBefore, &$listsRowsAfter): void {
        if ($listSavesListened) {
            $listsRowsBefore = $configurationSnapshots->listOptions('lists', lockForSave: true);
            $deletedListRowsBefore = $configurationSnapshots->listOptions($deletedListId, lockForSave: true);
        }
        // delete the lists options
        sqlStatement("DELETE FROM list_options WHERE list_id = ?", [$_POST['list_id']]);
        // delete the list from the master list-of-lists
        sqlStatement("DELETE FROM list_options WHERE list_id = 'lists' AND option_id=?", [$_POST['list_id']]);
        if ($listSavesListened) {
            $listsRowsAfter = $configurationSnapshots->listOptions('lists');
        }
    });
    EventAuditLogger::getInstance()->newEvent(
        "delete_list",
        $session->get('authUser'),
        $session->get('authProvider'),
        1,
        "List = " . $_POST['list_id']
    );
    if ($listSavesListened) {
        $configurationNotifier->listOptionsSaved($deletedListId, $deletedListRowsBefore, []);
        $configurationNotifier->listOptionsSaved('lists', $listsRowsBefore, $listsRowsAfter);
    }
}

$opt_line_no = 0;

// Given a string of multiple instances of code_type|code|selector,
// make a description for each.
// @TODO Instead should use a function from custom/code_types.inc.php and need to remove casing functions
function getCodeDescriptions($codes): string
{
    global $code_types;
    $arrcodes = explode('~', (string) $codes);
    $s = '';
    foreach ($arrcodes as $codestring) {
        if ($codestring === '') {
            continue;
        }
        $arrcode = explode('|', $codestring);
        $code_type = $arrcode[0];
        // test for code with a modifier.
        $modifier = '';
        $code = '';
        if (stripos($arrcode[1], ':') !== false) {
            $tmp = explode(':', $arrcode[1]);
            if (!empty($tmp[0] ?? null)) {
                $code = $tmp[0] ?? '';
                $modifier = $tmp[1] ?? '';
                $modifier .= ($tmp[2] ?? '') ? ":" . $tmp[2] : '';
                $modifier .= ($tmp[3] ?? '') ? ":" . $tmp[3] : '';
                $modifier .= ($tmp[4] ?? '') ? ":" . $tmp[4] : '';
            }
        } else {
            $code = $arrcode[1];
        }
        $selector = $arrcode[2];
        if ($code_type == 'PROD') {
            $row = sqlQuery("SELECT name FROM drugs WHERE drug_id = ?", [$code]);
            $desc = "$code:$selector " . $row['name'];
        } else {
            $row = sqlQuery("SELECT code_text FROM codes WHERE " .
                "code_type = ? AND " .
                "code = ? ORDER BY modifier LIMIT 1", [$code_types[$code_type]['id'], $code]);
            $desc = "$code_type:$code " . ucfirst(strtolower($row['code_text'] ?? ''));
        }
        $desc = str_replace('~', ' ', $desc);
        if (!empty($modifier ?? '')) {
            $desc .= " " . xl("Modifier") . ": " . $modifier;
        }
        if ($s) {
            $s .= '~';
        }
        $s .= $desc;
    }
    return $s;
}

/**
 * Write one option line to the form.
 */
function writeOptionLine($option_id, string $title, $seq, $default, $value, $mapping = '', $notes = '', $codes = '', $tog1 = '', $tog2 = '', $active = '1', $subtype = ''): void
{
    global $opt_line_no, $list_id;
    ++$opt_line_no;
    $bgcolor = "#" . (($opt_line_no & 1) ? "ddddff" : "ffdddd");
    $checked = $default ? " checked" : "";
    $checked_tog1 = $tog1 ? " checked" : "";
    $checked_tog2 = $tog2 ? " checked" : "";
    $checked_active = $active ? " checked" : "";

    echo " <tr>\n";

    echo "  <td>";
    //New line for hidden input, for update items
    echo "<input type='hidden' name='opt[" . attr($opt_line_no) . "][real_id]' value='" .
        attr($option_id) . "' size='12' maxlength='127' class='optin form-control form-control-sm' />";
    $id_name = "opt[" . attr($opt_line_no) . "][id]";
    if (PatientFinderColumnList::isColumnList($list_id)) {
        // A Patient Finder column (Patient List or Recent Patients): pick one of the finder's
        // own columns, a module's or a patient_data field; any other id is kept.
        $current_id = is_string($option_id) ? $option_id : '';
        // Read once per page, not once per row.
        static $patient_data_fields = null;
        if (!is_array($patient_data_fields)) {
            $patient_data_fields = QueryUtils::listTableFields('patient_data');
        }
        static $module_column_keys = null;
        if (!is_array($module_column_keys)) {
            $module_column_keys = PatientFinderColumnList::tryFrom(is_string($list_id) ? $list_id : '')
                ?->moduleColumnKeys(OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()) ?? [];
        }
        $choices = PatientFinderColumnList::columnChoices($current_id, $patient_data_fields, $module_column_keys);
        $id_groups = array_filter([
            xl('Combined columns') => $choices['combined'],
            xl('Module columns') => $choices['module'],
            xl('Patient data fields') => $choices['fields'],
            xl('Other') => $choices['other'],
        ]);
        echo "<select name='" . $id_name . "' class='optin form-control form-control-sm select-dropdown' data-width='100%'>";
        echo "<option value=''></option>";
        foreach ($id_groups as $group_label => $group_ids) {
            echo "<optgroup label='" . attr($group_label) . "'>";
            foreach ($group_ids as $choice_id) {
                $selected = $choice_id === $current_id ? " selected" : "";
                echo "<option value='" . attr($choice_id) . "'$selected>" . text($choice_id) . "</option>";
            }
            echo "</optgroup>";
        }
        echo "</select>";
    } else {
        echo "<input type='text' name='" . $id_name . "' value='" .
            attr($option_id) . "' size='12' maxlength='127' class='optin form-control form-control-sm' />";
    }
    echo "</td>\n";
    echo "  <td>";
    echo "<input type='text' name='opt[" . attr($opt_line_no) . "][title]' value='" .
        attr($title) . "' size='20' maxlength='127' class='optin form-control form-control-sm'>";
    echo "</td>\n";

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    // if not english and translating lists then show the translation
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $session->get('language_choice') > 1) {
        echo "  <td align='center' class='translation'>" . text(xl_list_label($title)) . "</td>\n";
    }
    echo "  <td>";
    echo "<input type='text' name='opt[" . attr($opt_line_no) . "][seq]' value='" .
        attr($seq) . "' size='4' maxlength='10' class='optin form-control form-control-sm' />";
    echo "</td>\n";

    echo "  <td>";
    echo "<input type='checkbox' name='opt[" . attr($opt_line_no) . "][default]' value='1' " .
        "onclick='defClicked(" . attr($opt_line_no) . ")' class='optin'$checked />";
    echo "</td>\n";

    if (preg_match('/Eye_QP_/', (string) $list_id)) {
        echo "  <td>";
        echo "<select name='opt[" . attr($opt_line_no) . "][activity]' class='optin'>";
        foreach (
            [
                1 => xl('Replace'),
                2 => xl('Append')
            ] as $key => $desc
        ) {
            echo "<option value='" . attr($key) . "'";
            if ($key == $active) {
                echo " selected";
            }
            echo ">" . text($desc) . "</option>";
        }
        echo "</select>";
        echo "</td>";
    } else {
        echo "  <td>";
        echo "<input type='checkbox' name='opt[" . attr($opt_line_no) . "][activity]' value='1' " . " class='optin'$checked_active />";
        echo "</td>\n";
    }
    // Tax rates, contraceptive methods and LBF names have an additional attribute.
    //
    if (in_array($list_id, ['taxrate', 'contrameth', 'lbfnames', 'transactions'])) {
        echo "  <td>";
        echo "<input type='text' name='opt[" . attr($opt_line_no) . "][value]' value='" .
            attr($value) . "' size='8' maxlength='15' class='optin' />";
        echo "</td>\n";
    } elseif ($list_id == 'adjreason') {
        // Adjustment reasons use option_value as a reason category.  This is
        // needed to distinguish between adjustments that change the invoice
        // balance and those that just shift responsibility of payment or
        // are used as comments.
        echo "  <td>";
        echo "<select name='opt[" . attr($opt_line_no) . "][value]' class='optin'>";
        foreach (
            [
                1 => xl('Charge adjustment'),
                2 => xl('Coinsurance'),
                3 => xl('Deductible'),
                4 => xl('Other pt resp'),
                5 => xl('Comment'),
            ] as $key => $desc
        ) {
            echo "<option value='" . attr($key) . "'";
            if ($key == $value) {
                echo " selected";
            }
            echo ">" . text($desc) . "</option>";
        }
        echo "</select>";
        echo "</td>\n";
    } elseif ($list_id == 'warehouse') {
        echo "  <td>\n";
        // Build a drop-down list of facilities.
        $query = "SELECT id, name FROM facility ORDER BY name";
        $fres = sqlStatement($query);
        echo "<select name='opt[" . attr($opt_line_no) . "][value]' class='optin'>";
        echo " <option value='0'>-- " . xlt('Unassigned') . " --\n";
        while ($frow = sqlFetchArray($fres)) {
            $facid = $frow['id'];
            echo " <option value='" . attr($facid) . "'";
            if ($facid == $value) {
                echo " selected";
            }
            echo ">" . text($frow['name']) . "\n";
        }
        echo " </select>\n";
        echo " </td>\n";
    } elseif ($list_id == 'abook_type') { // Address book categories use option_value to flag category as a
        // person-centric vs company-centric vs indifferent.
        echo "  <td>";
        echo "<select name='opt[" . attr($opt_line_no) . "][value]' class='optin'>";
        foreach (
            [
                1 => xl('Unassigned'),
                2 => xl('Person'),
                3 => xl('Company'),
            ] as $key => $desc
        ) {
            echo "<option value='" . attr($key) . "'";
            if ($key == $value) {
                echo " selected";
            }
            echo ">" . text($desc) . "</option>";
        }
        echo "</select>";
        echo "</td>\n";
    } elseif ($list_id == 'immunizations') { // Immunization categories use option_value to map list items to CVX codes.
        echo "  <td>";
        echo "<input type='text' size='10' name='opt[" . attr($opt_line_no) . "][value]' " .
            "value='" . attr($value) . "' onclick='sel_cvxcode(this)' " .
            "title='" . xla('Click to select or change CVX code') . "'/>";
        echo "</td>\n";
    } elseif (PatientFinderColumnList::isColumnList($list_id)) {
        echo "  <td>";
        echo generate_select_list("opt[$opt_line_no][toggle_setting_1]", 'Sort_Direction', $tog1, 'Sort Direction', '', 'option');
        echo "</td>\n";
    }

    if ($list_id == 'apptstat' || $list_id == 'groupstat') {
        [$apptstat_color, $apptstat_timealert] = explode("|", (string) $notes);
        echo "  <td>";
        echo "<input type='text' class='optin' data-jscolor='' name='opt[" . attr($opt_line_no) . "][apptstat_color]' value='" .
            attr($apptstat_color) . "' size='7' maxlength='7' />";
        echo "</td>\n";
        echo "  <td>";
        echo "<input type='text' name='opt[" . attr($opt_line_no) . "][apptstat_timealert]' value='" .
            attr($apptstat_timealert) . "' size='2' maxlength='2' class='optin' />";
        echo "</td>\n";
        echo "  <td>";
        echo "<input type='checkbox' name='opt[" . attr($opt_line_no) . "][toggle_setting_1]' value='1' " .
            "onclick='defClicked(" . attr($opt_line_no) . ")' class='optin'$checked_tog1 />";
        echo "</td>\n";
        echo "  <td>";
        echo "<input type='checkbox' name='opt[" . attr($opt_line_no) . "][toggle_setting_2]' value='1' " .
            "onclick='defClicked(" . attr($opt_line_no) . ")' class='optin'$checked_tog2 />";
        echo "</td>\n";
    } else {
        // IPPF includes the ability to map each list item to a "master" identifier.
        // Sports teams use this for some extra info for fitness levels.
        if (OEGlobalsBag::getInstance()->get('ippf_specific') || $list_id == 'fitness') {
            echo "  <td>";
            echo "<input type='text' name='opt[" . attr($opt_line_no) . "][mapping]' value='" .
                attr($mapping) . "' size='12' maxlength='15' class='optin' />";
            echo "</td>\n";
        }
        echo "  <td>";
        echo "<input type='text' name='opt[" . attr($opt_line_no) . "][notes]' value='" .
            attr($notes) . "' size='25' maxlength='255' class='optin form-control form-control-sm' ";
        echo "/>";
        echo "</td>\n";
    }

    echo "  <td>";
    echo "<input type='text' name='opt[" . attr($opt_line_no) . "][codes]' title='" .
        xla('Code(s)') . "' value='" .
        attr($codes) . "' onclick='select_clin_term_code(this)' size='25' maxlength='255' class='optin form-control form-control-sm' />";
    echo "</td>\n";

    if (str_ends_with((string) $list_id, '_issue_list')) {
        echo "  <td>";
        echo generate_select_list("opt[$opt_line_no][subtype]", 'issue_subtypes', $subtype, 'Subtype', ' ', 'optin');
        echo "</td>\n";
    }
    if (preg_match('/Eye_QP_/', (string) $list_id)) {
        echo "<input type='hidden' name='opt[" . attr($opt_line_no) . "][subtype]' value='" . attr($subtype) . "' />";
        echo "<input type='hidden' name='opt[" . attr($opt_line_no) . "][mapping]' value='" . attr($mapping) . "' />";
    }
    echo " </tr>\n";
}

// Write a form line as above but for the special case of the Fee Sheet.
//
function writeFSLine($category, $option, $codes): void
{
    global $opt_line_no;

    ++$opt_line_no;
    $bgcolor = "#" . (($opt_line_no & 1) ? "ddddff" : "ffdddd");

    $descs = getCodeDescriptions($codes);

    echo " <tr>\n";

    echo "  <td>";
    echo "<input type='text' name='opt[" . attr($opt_line_no) . "][category]' value='" .
        attr($category) . "' size='20' maxlength='63' class='optin' />";
    echo "</td>\n";

    echo "  <td>";
    echo "<input type='text' name='opt[" . attr($opt_line_no) . "][option]' value='" .
        attr($option) . "' size='20' maxlength='63' class='optin' />";
    echo "</td>\n";

    // displayCodes() draws the codes from the hidden fields, as it does after
    // adding or deleting one, with a drug choice for HCPCS codes.
    echo "  <td align='left' class='optcell'>";
    echo "   <div id='codelist_" . attr($opt_line_no) . "'></div>";
    echo "<a href='' onclick='return select_code(" . attr($opt_line_no) . ")'>";
    echo "[" . xlt('Add') . "]</a>";

    echo "<input type='hidden' name='opt[" . attr($opt_line_no) . "][codes]' value='" .
        attr($codes) . "' />";
    echo "<input type='hidden' name='opt[" . attr($opt_line_no) . "][descs]' value='" .
        attr($descs) . "' />";
    echo "<script>displayCodes(" . (int) $opt_line_no . ");</script>";
    echo "</td>\n";

    echo " </tr>\n";
}


/**
 * Helper functions for writeITLine() and writeCTLine().
 */
function ctGenCell($opt_line_no, $data_array, $name, $size, $maxlength, $title = ''): string
{
    $value = $data_array[$name] ?? '';
    $s = "  <td";
    if ($title) {
        $s .= " title='" . attr($title) . "'";
    }
    $s .= ">";
    $s .= "<input type='text' name='opt[" . attr($opt_line_no) . "][" . attr($name) . "]' value='";
    $s .= attr($value);
    $s .= "' size='" . attr($size) . "' maxlength='" . attr($maxlength) . "' class='optin' />";
    $s .= "</td>\n";
    return $s;
}

function ctGenCbox($opt_line_no, $data_array, $name, $title = ''): string
{
    $checked = empty($data_array[$name]) ? '' : 'checked ';
    $s = "  <td";
    if ($title) {
        $s .= " title='" . attr($title) . "'";
    }
    $s .= ">";
    $s .= "<input type='checkbox' name='opt[" . attr($opt_line_no) . "][" . attr($name) . "]' value='1' ";
    $s .= "$checked/>";
    $s .= "</td>\n";
    return $s;
}

function ctSelector($opt_line_no, $data_array, $name, $option_array, $title = ''): string
{
    $value = $data_array[$name] ?? '';
    $s = "  <td title='" . attr($title) . "'>";
    $s .= "<select name='opt[" . attr($opt_line_no) . "][" . attr($name) . "]' class='optin'>";
    foreach ($option_array as $key => $desc) {
        $s .= "<option value='" . attr($key) . "'";
        if ($key == $value) {
            $s .= " selected";
        }
        $s .= ">" . text($desc) . "</option>";
    }
    $s .= "</select>";
    $s .= "</td>\n";
    return $s;
}

// Write a form line as above but for the special case of Code Types.
//
function writeCTLine($ct_array): void
{
    global $opt_line_no, $ct_external_options;

    ++$opt_line_no;
    $bgcolor = "#" . (($opt_line_no & 1) ? "ddddff" : "ffdddd");

    echo " <tr>\n";

    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_active',
        xl('Is this code type active?')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_key',
        6,
        15,
        xl('Unique human-readable identifier for this type')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_id',
        2,
        11,
        xl('Unique numeric identifier for this type')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_label',
        6,
        30,
        xl('Label for this type')
    );
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    // if not english and translating lists then show the translation
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $session->get('language_choice') > 1) {
        $ctLabelStr = is_string($ct_array['ct_label'] ?? null) ? $ct_array['ct_label'] : '';
        echo "  <td align='center' class='translation'>" . text(xl_list_label($ctLabelStr)) . "</td>\n";
    }
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_seq',
        2,
        3,
        xl('Numeric display order')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_mod',
        1,
        2,
        xl('Length of modifier, 0 if none')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_just',
        4,
        15,
        xl('If billing justification is used enter the name of the diagnosis code type.')
    );
    echo ctGenCell(
        $opt_line_no,
        $ct_array,
        'ct_mask',
        6,
        9,
        xl('Specifies formatting for codes. # = digit, @ = alpha, * = any character. Empty if not used.')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_claim',
        xl('Is this code type used in claims?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_fee',
        xl('Are fees charged for this type?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_rel',
        xl('Does this type allow related codes?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_nofs',
        xl('Is this type hidden in the fee sheet?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_proc',
        xl('Is this a procedure/service type?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_diag',
        xl('Is this a diagnosis type?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_term',
        xl('Is this a Clinical Term code type?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_problem',
        xl('Is this a Medical Problem code type?')
    );
    echo ctGenCBox(
        $opt_line_no,
        $ct_array,
        'ct_drug',
        xl('Is this a Medication type?')
    );
    echo ctSelector(
        $opt_line_no,
        $ct_array,
        'ct_external',
        $ct_external_options,
        xl('Is this using external sql tables? If it is, then choose the format.')
    );
    echo " </tr>\n";
}

/**
 * Special case of Issue Types
 */
function writeITLine($it_array): void
{
    global $opt_line_no;
    ++$opt_line_no;
    $bgcolor = "#" . (($opt_line_no & 1) ? "ddddff" : "ffdddd");
    echo " <tr>\n";
    echo ctSelector($opt_line_no, $it_array, 'category', IssueTypeRegistry::issueTypeCategories(), xl('OpenEMR Application Category'));
    echo ctGenCBox($opt_line_no, $it_array, 'active', xl('Is this active?'));
    echo ctGenCell($opt_line_no, $it_array, 'ordering', 4, 10, xl('Order{{Sequence}}'));
    echo ctGenCell($opt_line_no, $it_array, 'type', 15, 75, xl('Issue Type'));
    echo ctGenCell($opt_line_no, $it_array, 'plural', 15, 75, xl('Plural'));

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $language_choice = $session->get('language_choice');
    // if not english and translating lists then show the translation
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
        $pluralStr = is_string($it_array['plural'] ?? null) ? $it_array['plural'] : '';
        echo "  <td align='center' class='translation'>" . text(xl_list_label($pluralStr)) . "</td>\n";
    }
    echo ctGenCell($opt_line_no, $it_array, 'singular', 15, 75, xl('Singular'));
    // if not english and translating lists then show the translation
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
        $singularStr = is_string($it_array['singular'] ?? null) ? $it_array['singular'] : '';
        echo "  <td align='center' class='translation'>" . text(xl_list_label($singularStr)) . "</td>\n";
    }
    echo ctGenCell($opt_line_no, $it_array, 'abbreviation', 5, 10, xl('Abbreviation'));
    // if not english and translating lists then show the translation
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
        $abbrStr = is_string($it_array['abbreviation'] ?? null) ? $it_array['abbreviation'] : '';
        echo "  <td align='center' class='translation'>" . text(xl_list_label($abbrStr)) . "</td>\n";
    }
    echo ctSelector($opt_line_no, $it_array, 'style', IssueTypeRegistry::issueTypeStyles(), xl('Standard; Simplified: only title, start date, comments and an Active checkbox;no diagnosis, occurrence, end date, referred-by or sports fields. ; Football Injury'));
    echo ctGenCBox($opt_line_no, $it_array, 'force_show', xl('Show this category on the patient summary screen even if no issues have been entered for this category.'));

    echo "<td>";
    echo "<select name='opt[" . attr($opt_line_no) . "][aco_spec]' class='optin'>";
    echo "<option value=''></option>";
    echo AclExtended::genAcoHtmlOptions($it_array['aco_spec']);
    echo "</select>";
    echo "</td>";

    echo " </tr>\n";
}

?>
<!DOCTYPE html>
<html>
<head>
    <?php echo Header::setupHeader(['select2', 'jscolor']); ?>
    <title><?php echo xlt('List Editor'); ?></title>
    <style>
        .optin {
            background-color: transparent;
        }

        .help {
            cursor: help;
        }

        .translation {
            color: var(--success);
        }

        #theform input[type=text],
        .optin {
            color: var(--black);
        }
    </style>
    <script>
        $(function () {
            $(".select-dropdown").select2({
                theme: "bootstrap4",
                <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/select2.js.php'); ?>
            });
            if (typeof error !== 'undefined') {
                if (error) {
                    alertMsg(error);
                }
            }
        });
        $(document).on('select2:open', () => {
            document.querySelector('.select2-search__field').focus();
        });
        // Keeping track of code picker requests.
        var current_lino = 0;
        var current_sel_name = '';
        var current_sel_clin_term = '';

        // The active inventory drugs related to each HCPCS code, so a Fee Sheet
        // entry can say which product its line takes the NDC and units from.
        var hcpcsDrugChoices = <?php echo json_encode($list_id == 'feesheet' ? HcpcsDrugDefaults::choicesByCode() : [], JSON_THROW_ON_ERROR); ?>;

        // Given a line number, redisplay its descriptive list of codes.
        // This is for Fee Sheet administration. The descriptions are plain
        // text (code and drug names), so they're added as text, not HTML.
        function displayCodes(lino) {
            var f = document.forms[0];
            var div = document.getElementById('codelist_' + lino);
            div.textContent = '';
            var descs = f['opt[' + lino + '][descs]'].value;
            if (!descs.length) {
                return;
            }
            var arrdescs = descs.split('~');
            var arrcodes = f['opt[' + lino + '][codes]'].value.split('~');
            for (let i = 0; i < arrdescs.length; ++i) {
                var a = document.createElement('a');
                a.href = '';
                a.title = <?php echo xlj('Delete'); ?>;
                a.onclick = function () {
                    return delete_code(lino, i);
                };
                a.textContent = '[x]\u00a0';
                div.append(a, arrdescs[i]);
                var choice = drugChoice(lino, i, arrcodes[i] || '');
                if (choice) {
                    div.append(' ', choice);
                }
                div.append(document.createElement('br'));
            }
        }

        // A dropdown of the inventory drugs related to a Fee Sheet entry's HCPCS
        // code ("HCPCS|J1010|<drug_id>"), or null when the code has none. "Default"
        // leaves the choice to the fee sheet (the related drug in stock, then by name).
        function drugChoice(lino, seqno, codestring) {
            var parts = codestring.split('|');
            if (parts[0] !== 'HCPCS') {
                return null;
            }
            var choices = hcpcsDrugChoices[parts[1].split(':')[0]];
            if (!choices) {
                return null;
            }
            var select = document.createElement('select');
            select.className = 'form-control form-control-sm d-inline-block w-auto';
            select.title = <?php echo xlj('Inventory drug for this code'); ?>;
            select.add(new Option(<?php echo xlj('Drug: default'); ?>, ''));
            for (const choice of choices) {
                select.add(new Option(choice.label, choice.id));
            }
            select.value = parts[2] || '';
            if (select.selectedIndex < 0) {
                select.selectedIndex = 0;
            }
            select.onchange = function () {
                set_drug(lino, seqno, select.value);
            };
            return select;
        }

        // Store the chosen drug as the selector of the entry's code.
        function set_drug(lino, seqno, drugId) {
            var celem = document.forms[0]['opt[' + lino + '][codes]'];
            var arrcodes = celem.value.split('~');
            var parts = arrcodes[seqno].split('|');
            arrcodes[seqno] = parts[0] + '|' + parts[1] + '|' + drugId;
            celem.value = arrcodes.join('~');
        }

        // Helper function to remove a Fee Sheet code.
        function dc_substring(s, i) {
            var r = '';
            var j = s.indexOf('~', i);
            if (j < 0) { // deleting last segment
                if (i > 0) r = s.substring(0, i - 1); // omits trailing ~
            } else { // not last segment
                r = s.substring(0, i) + s.substring(j + 1);
            }
            return r;
        }

        // Remove a generated Fee Sheet code.
        function delete_code(lino, seqno) {
            var f = document.forms[0];
            var celem = f['opt[' + lino + '][codes]'];
            var delem = f['opt[' + lino + '][descs]'];
            var ci = 0;
            var di = 0;
            for (var i = 0; i < seqno; ++i) {
                ci = celem.value.indexOf('~', ci) + 1;
                di = delem.value.indexOf('~', di) + 1;
            }
            celem.value = dc_substring(celem.value, ci);
            delem.value = dc_substring(delem.value, di);
            displayCodes(lino);
            return false;
        }

        // This invokes the find-code popup.
        // For Fee Sheet administration.
        function select_code(lino) {
            current_sel_name = '';
            current_sel_clin_term = '';
            current_lino = lino;
            dlgopen('../patient_file/encounter/find_code_dynamic.php', '_blank', 900, 600);
            return false;
        }

        // This invokes the find-code popup.
        // For CVX/immunization code administration.
        function sel_cvxcode(e) {
            current_sel_clin_term = '';
            current_sel_name = e.name;
            dlgopen('../patient_file/encounter/find_code_dynamic.php?codetype=CVX', '_blank', 900, 600);
        }

        // This invokes the find-code popup.
        function select_clin_term_code(e) {
            current_sel_name = '';
            current_sel_clin_term = e.name;
            dlgopen('../patient_file/encounter/find_code_dynamic.php', '_blank', 900, 600);
        }

        // This is for callback by the find-code popup.
        function set_related(codetype, code, selector, codedesc, modifier = '') {
            var f = document.forms[0];
            if (current_sel_clin_term) {
                // Coming from the Clinical Terms Code(s) edit
                var e = f[current_sel_clin_term];
                var s = e.value;
                if (code) {
                    if (s.length > 0) {
                        s += ';';
                    }
                    s += codetype + ':' + code;
                } else {
                    s = '';
                }
                e.value = s;
            } else if (current_sel_name) {
                // Coming from Immunizations edit
                var e = f[current_sel_name];
                var s = e.value;
                if (code) {
                    s = code;
                } else {
                    s = '0';
                }
                e.value = s;
            } else {
                // Coming from Fee Sheet edit
                var celem = f['opt[' + current_lino + '][codes]'];
                var delem = f['opt[' + current_lino + '][descs]'];
                var i = 0;
                while ((i = codedesc.indexOf('~')) >= 0) {
                    codedesc = codedesc.substring(0, i) + ' ' + codedesc.substring(i + 1);
                }
                if (code) {
                    if (modifier) {
                        code = code + ':' + modifier;
                    }
                    if (celem.value) {
                        celem.value += '~';
                        delem.value += '~';
                    }
                    celem.value += codetype + '|' + code + '|' + selector;
                    if (codetype == 'PROD') {
                        delem.value += code + ':' + selector + ' ' + codedesc;
                    } else {
                        delem.value += codetype + ':' + code + ' ' + codedesc;
                    }
                } else {
                    celem.value = '';
                    delem.value = '';
                }
                displayCodes(current_lino);
            }
        }

        // This is for callback by the find-code popup.
        // Deletes the specified codetype:code from the currently selected list.
        function del_related(s) {
            var f = document.forms[0];
            if (current_sel_clin_term) {
                // Coming from the Clinical Terms Code(s) edit
                my_del_related(s, f[current_sel_clin_term], false);
            } else if (current_sel_name) {
                // Coming from Immunizations edit
                f[current_sel_name].value = '0';
            } else {
                // Coming from Fee Sheet edit
                f['opt[' + current_lino + '][codes]'].value = '';
                f['opt[' + current_lino + '][descs]'].value = '';
                displayCodes(current_lino);
            }
        }

        // This is for callback by the find-code popup.
        // Returns the array of currently selected codes with each element in codetype:code format.
        function get_related() {
            var f = document.forms[0];
            if (current_sel_clin_term) {
                return f[current_sel_clin_term].value.split(';');
            }
            return [];
        }

        // Called when a "default" checkbox is clicked.  Clears all the others.
        function defClicked(lino) {
            var f = document.forms[0];
            for (var i = 1; f['opt[' + i + '][default]']; ++i) {
                if (i != lino) f['opt[' + i + '][default]'].checked = false;
            }
        }

        // Form validation and submission.
        // This needs more validation.
        function mysubmit() {
            var f = document.forms[0];
            if (f.list_id.value == 'code_types') {
                for (var i = 1; f['opt[' + i + '][ct_key]'].value; ++i) {
                    var ikey = 'opt[' + i + ']';
                    for (var j = i + 1; f['opt[' + j + '][ct_key]'].value; ++j) {
                        var jkey = 'opt[' + j + ']';
                        if (f[ikey + '[ct_key]'].value == f[jkey + '[ct_key]'].value) {
                            alert(<?php echo xlj('Error: duplicated name on line') ?> +' ' + j);
                            return;
                        }
                        if (parseInt(f[ikey + '[ct_id]'].value) == parseInt(f[jkey + '[ct_id]'].value)) {
                            alert(<?php echo xlj('Error: duplicated ID on line') ?> +' ' + j);
                            return;
                        }
                    }
                }
            } else if (f['opt[1][id]']) {
                // Check for duplicate IDs.
                for (var i = 1; f['opt[' + i + '][id]']; ++i) {
                    var ikey = 'opt[' + i + '][id]';
                    if (f[ikey].value == '') continue;
                    for (var j = i + 1; f['opt[' + j + '][id]']; ++j) {
                        var jkey = 'opt[' + j + '][id]';
                        if (f[ikey].value.toUpperCase() == f[jkey].value.toUpperCase()) {
                            alert(<?php echo xlj('Error: duplicated ID') ?> +': ' + f[jkey].value);
                            f[jkey].scrollIntoView();
                            f[jkey].focus();
                            f[jkey].select();
                            return;
                        }
                    }
                }
            }
            f.submit();
        }

        // This is invoked when a new list is chosen.
        // Disables all buttons and actions so certain bad things cannot happen.
        function listSelected() {
            var f = document.forms[0];
            // For jQuery 1.6 and later, change ".attr" to ".prop".
            $(":button").attr("disabled", true);
            f.formaction.value = '';
            f.submit();
        }

    </script>

</head>
<body class="body_top">
    <form method='post' name='theform' id='theform' action='edit_list.php'>
        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
        <input type="hidden" id="list_from" name="list_from" value="<?php echo attr($list_from); ?>" />
        <input type="hidden" id="list_to" name="list_to" value="<?php echo attr($list_to); ?>" />
        <nav class="navbar navbar-light bg-light navbar-expand-md fixed-top">
            <div class="container-fluid">
                <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbar-list" aria-controls="navbar-list" aria-expanded="false" aria-label="Toggle navigation"><span class="navbar-toggler-icon"></span></button>
                <a class="navbar-brand" href="#"><?php echo xlt('Manage Lists'); ?></a>

                <!-- Collect the nav links, forms, and other content for toggling -->
                <div class="collapse navbar-collapse" id="navbar-list">
                    <ul class="nav navbar-nav">
                        <li class="nav-item"><a class="nav-link" href="#" data-toggle="modal" data-target="#modal-new-list"><i class="fa fa-plus"></i>&nbsp;<?php echo xlt('New List'); ?></a></li>
                        <li class="nav-item"><a class="nav-link deletelist" href="#" id="<?php echo attr($list_id); ?>"><i class="fa fa-trash"></i>&nbsp;<?php echo xlt('Delete List'); ?></a></li>
                    </ul>
                    <input type="hidden" name="formaction" id="formaction" />
                    <div class="form-inline my-2 my-lg-0 navbar-left">
                        <select name='list_id' class="form-control select-dropdown" id="list_id">
                            <?php
                            /*
                             * Keep proper list name (otherwise list name changes according to
                             * the options shown on the screen).
                             */
                            $list_id_container = (string) ($_GET["list_id_container"] ?? '');
                            if ($list_id_container !== '') {
                                $list_id = $list_id_container;
                            }

                            // List order depends on language translation options.
                            $lang_id = empty($language_choice) ? '1' : $language_choice;

                            if (!OEGlobalsBag::getInstance()->getBoolean('translate_lists')) {
                                $res = sqlStatement("SELECT option_id, title FROM list_options WHERE " .
                                    "list_id = 'lists' ORDER BY title, seq");
                            } else {
                                // Use and sort by the translated list name.
                                $res = sqlStatement(
                                    "SELECT lo.option_id, " .
                                    "COALESCE((SELECT ld.definition FROM lang_constants AS lc, lang_definitions AS ld " .
                                    "WHERE lc.constant_name = lo.title AND ld.cons_id = lc.cons_id AND ld.lang_id = ? " .
                                    "AND ld.definition IS NOT NULL AND ld.definition != '' LIMIT 1), lo.title) AS title " .
                                    "FROM list_options AS lo " .
                                    "WHERE lo.list_id = 'lists' AND lo.edit_options = 1 " .
                                    "ORDER BY title, lo.seq",
                                    [$lang_id]
                                );
                            }

                            while ($row = sqlFetchArray($res)) {
                                // This allows the list to default to the first item on the list
                                //   when the list_id request parameter is blank.
                                if (($blank_list_id) && ($list_id == 'language')) {
                                    $list_id = $row['option_id'];
                                    $blank_list_id = false;
                                }

                                $key = $row['option_id'];
                                echo "<option value='" . attr($key) . "'";
                                if ($key == $list_id) {
                                    echo " selected";
                                }
                                echo ">" . text($row['title']) . "</option>\n";
                            }

                            ?>
                        </select>
                    </div>

                    <!--Added filter-->
                    <script>
                        function lister() {
                            var queryParams = getQueryStringAsObject();
                            var list_from = parseInt($("#list-from").val());
                            var list_to = parseInt($("#list-to").val());
                            var list_id_container = $("#list_id").val();

                            if (list_from > list_to) {
                                alert(<?php echo xlj("Please enter a enter valid range"); ?>);
                                return false;
                            }
                            if (list_from >= 0) {
                                queryParams['list_from'] = list_from;
                            }

                            if (list_to >= 0) {
                                queryParams['list_to'] = list_to;
                            }
                            if (list_id_container.length > 0) {
                                queryParams['list_id_container'] = list_id_container;
                            }
                            var urlParts = document.URL.split('?');
                            var newUrl = urlParts[0] + '?' + $.param(queryParams);
                            window.location.replace(newUrl);
                        }
                    </script>
                    <?php
                    if ($list_id == 'feesheet') {
                        $records_per_page = 150;
                    }
                    $urlFrom = ($list_from > 0 ? $list_from : 1);
                    $urlTo = ($list_to > 0 ? $list_to : $records_per_page);
                    ?>
                    <div class="blck-filter float-left w-auto my-2 my-lg-0" style="display: none;">
                        <div id="input-type-from" class="float-left"><?php echo xlt("From"); ?>&nbsp;<input autocomplete="off" id="list-from" value="<?php echo attr($urlFrom); ?>" style="margin-right: 10px; width: 40px;">
                            <?php echo xlt("To{{Range}}"); ?>&nbsp;<input autocomplete="off" id="list-to" value="<?php echo attr($urlTo); ?>" style=" margin-right: 10px; width: 40px;">
                        </div>
                        <div class="float-left"><input type="button" value="<?php echo xla('Show records'); ?>" onclick="lister()"></div>
                    </div>
                    <!--Happy end-->
                    <div class="float-left ml-2 my-2 my-lg-0" id="total-record"></div>
                </div><!-- /.navbar-collapse -->
            </div>
        </nav>

        <table class="table table-striped table-sm" style="margin-top: 55px;">
            <thead>
            <tr>
                <?php if ($list_id == 'feesheet') : ?>
                    <th><?php echo xlt('Group'); ?></th>
                    <th><?php echo xlt('Option'); ?></th>
                    <th><?php echo xlt('Generates'); ?></th>
                <?php elseif ($list_id == 'code_types') : ?>
                    <th><?php echo xlt('Active{{Code}}'); ?></th>
                    <th><?php echo xlt('Key'); ?></th>
                    <th><?php echo xlt('ID'); ?></th>
                    <th><?php echo xlt('Label'); ?></th>
                    <?php //show translation column if not english and the translation lists flag is set
                    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
                        echo "<th class='font-weight-bold'>" . xlt('Translation') . "<span class='help' title='" . xla('The translated Title that will appear in current language') . "'> (?)</span></th>";
                    } ?>
                    <th><?php echo xlt('Seq'); ?></th>
                    <th><?php echo xlt('ModLength'); ?></th>
                    <th><?php echo xlt('Justify'); ?></th>
                    <th><?php echo xlt('Mask'); ?></th>
                    <th><?php echo xlt('Claims'); ?></th>
                    <th><?php echo xlt('Fees'); ?></th>
                    <th><?php echo xlt('Relations'); ?></th>
                    <th><?php echo xlt('Hide'); ?></th>
                    <th><?php echo xlt('Procedure'); ?></th>
                    <th><?php echo xlt('Diagnosis'); ?></th>
                    <th><?php echo xlt('Clinical Term'); ?></th>
                    <th><?php echo xlt('Medical Problem'); ?></th>
                    <th><?php echo xlt('Drug'); ?></th>
                    <th><?php echo xlt('External'); ?></th>
                <?php elseif ($list_id == 'apptstat' || $list_id == 'groupstat') : ?>
                    <th><?php echo xlt('ID'); ?></th>
                    <th><?php echo xlt('Title'); ?></th>
                    <th><?php echo xlt('Order{{Sequence}}'); ?></th>
                    <th><?php echo xlt('Default'); ?></th>
                    <th><?php echo xlt('Active{{Appointment}}'); ?></th>
                    <th><?php echo xlt('Color'); ?></th>
                    <th><?php echo xlt('Alert Time'); ?></th>
                    <th><?php echo xlt('Check In'); ?>&nbsp;&nbsp;&nbsp;&nbsp;</th>
                    <th><?php echo xlt('Check Out'); ?></th>
                    <th><?php echo xlt('Code(s)'); ?></th>
                <?php elseif ($list_id == 'issue_types') : ?>
                    <th><?php echo xlt('OpenEMR Application Category'); ?></th>
                    <th><?php echo xlt('Active{{Issue}}'); ?></th>
                    <th><?php echo xlt('Order{{Sequence}}'); ?></th>
                    <th><?php echo xlt('Type'); ?></th>
                    <th><?php echo xlt('Plural'); ?></th>
                    <?php //show translation column if not english and the translation lists flag is set
                    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
                        echo "<th>" . xlt('Translation') . "<span class='help' title='" . xla('The translated Title that will appear in current language') . "'> (?)</span></th>";
                    } ?>
                    <th><?php echo xlt('Singular'); ?></th>
                    <?php //show translation column if not english and the translation lists flag is set
                    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
                        echo "<th>" . xlt('Translation') . "<span class='help' title='" . xla('The translated Title that will appear in current language') . "'> (?)</span></th>";
                    } ?>
                    <th><?php echo xlt('Mini'); ?></th>
                    <?php //show translation column if not english and the translation lists flag is set
                    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
                        echo "<th>" . xlt('Translation') . "<span class='help' title='" . xla('The translated Title that will appear in current language') . "'> (?)</span></th>";
                    } ?>
                    <th><?php echo xlt('Style'); ?></th>
                    <th><?php echo xlt('Force Show'); ?></th>
                    <th><?php echo xlt('Access Control'); ?></th>
                <?php else : ?>
                    <th title='<?php echo xla('Click to edit'); ?>'><?php echo xlt('ID'); ?></th>
                    <th><?php echo xlt('Title'); ?></th>
                    <?php //show translation column if not english and the translation lists flag is set
                    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
                        echo "<th>" . xlt('Translation') . "<span class='help' title='" . xla('The translated Title that will appear in current language') . "'> (?)</span></th>";
                    } ?>
                    <th><?php echo xlt('Order{{Sequence}}'); ?></th>
                    <th><?php echo xlt('Default'); ?></th>
                    <th><?php echo xlt('Active'); ?></th>
                    <?php if ($list_id == 'taxrate') { ?>
                        <th><?php echo xlt('Rate'); ?></th>
                    <?php } elseif ($list_id == 'contrameth') { ?>
                        <th><?php echo xlt('Effectiveness'); ?></th>
                    <?php } elseif ($list_id == 'lbfnames' || $list_id == 'transactions') { ?>
                        <th title='<?php echo xla('Number of past history columns'); ?>'><?php echo xlt('Repeats'); ?></th>
                    <?php } elseif ($list_id == 'fitness') { ?>
                        <th><?php echo xlt('Color:Abbr'); ?></th>
                    <?php } elseif ($list_id == 'adjreason' || $list_id == 'abook_type') { ?>
                        <th><?php echo xlt('Type'); ?></th>
                    <?php } elseif ($list_id == 'warehouse') { ?>
                        <th><?php echo xlt('Facility'); ?></th>
                    <?php } elseif ($list_id == 'immunizations') { ?>
                        <th>&nbsp;&nbsp;&nbsp;&nbsp;<?php echo xlt('CVX Code Mapping'); ?></th>
                    <?php } elseif (PatientFinderColumnList::isColumnList($list_id)) { ?>
                        <th>&nbsp;&nbsp;&nbsp;&nbsp;<?php echo xlt('Default Sort Direction'); ?></th>
                    <?php }
                    if (OEGlobalsBag::getInstance()->get('ippf_specific')) { ?>
                        <th><?php echo xlt('Global ID'); ?></th>
                    <?php } ?>
                    <th><?php
                    if ($list_id == 'language') {
                        echo xlt('ISO 639 Code');
                    } elseif (in_array($list_id, ['personal_relationship', 'religious_affiliation', 'ethnicity', 'race', 'drug_route'])) {
                        echo xlt('HL7-V3 Concept Code');
                    } elseif ($list_id == 'Immunization_Completion_Status') {
                        echo xlt('Treatment Completion Status');
                    } elseif ($list_id == 'race') {
                        echo xlt('CDC Code');
                    } elseif ($list_id == 'Immunization_Manufacturer') {
                        echo xlt('MVX Code');
                    } elseif ($list_id == 'marital') {
                        echo xlt('Marital Status');
                    } elseif ($list_id == 'county') {
                        echo xlt('INCITS Code'); //International Committee for Information Technology Standards
                    } elseif ($list_id == 'immunization_registry_status' || $list_id == 'imm_vac_eligibility_results') {
                        echo xlt('IIS Code');
                    } elseif ($list_id == 'publicity_code') {
                        echo xlt('CDC Code');
                    } elseif ($list_id == 'immunization_refusal_reason' || $list_id == 'immunization_informationsource') {
                        echo xlt('CDC-NIP Code');
                    } elseif ($list_id == 'next_of_kin_relationship' || $list_id == 'immunization_administered_site') {
                        echo xlt('HL7 Code');
                    } elseif ($list_id == 'immunization_observation') {
                        echo xlt('LOINC Code');
                    } elseif ($list_id == 'page_validation') {
                        echo xlt('Page Validation');
                    } elseif ($list_id == 'lbfnames') {
                        echo xlt('Attributes');
                    } elseif ($list_id == "external_patient_education") {
                        echo xlt('External URL');
                    } elseif ($list_id == "default_open_tabs") {
                        echo xlt("URL");
                    } elseif (PatientFinderColumnList::isColumnList($list_id)) {
                        // PatientFinderColumnRegistryFactory reads the column width from notes.
                        echo xlt('Width (px, rem, em or %)');
                    } else {
                        echo xlt('Notes');
                    } ?></th>

                    <th><?php echo xlt('Code(s)'); ?></th>
                    <?php
                    if (str_ends_with((string) $list_id, '_issue_list')) { ?>
                        <th><?php echo xlt('Subtype'); ?></th>
                        <?php
                    }
                endif; // end not fee sheet ?>
            </tr>
            </thead>
            <tbody>
            <?php
            // Get the selected list's elements.
            $total_rows = 0;
            if ($list_id) {
                $sql_limits = 'ASC LIMIT 0, ' . (int) $records_per_page;
                if ($list_from > 0) {
                    $list_from--;
                }
                if ($list_to > 0) {
                    $sql_limits = ' ASC LIMIT ' . ($list_to - $list_from) . ' OFFSET ' . $list_from;
                }

                if ($list_id == 'feesheet') {
                    $res = sqlStatement("SELECT count(*) as total_rows FROM fee_sheet_options ORDER BY fs_category, fs_option");
                    $total_rows = sqlFetchArray($res)["total_rows"];

                    $res = sqlStatement("SELECT * FROM fee_sheet_options " .
                        "ORDER BY fs_category, fs_option " . $sql_limits);
                    while ($row = sqlFetchArray($res)) {
                        writeFSLine($row['fs_category'], $row['fs_option'], $row['fs_codes']);
                    }
                    for ($i = 0; $i < 3; ++$i) {
                        writeFSLine('', '', '');
                    }
                } elseif ($list_id == 'code_types') {
                    $res = sqlStatement("SELECT count(*) as total_rows FROM code_types ORDER BY ct_seq, ct_key");
                    $total_rows = sqlFetchArray($res)["total_rows"];

                    $res = sqlStatement("SELECT * FROM code_types " .
                        "ORDER BY ct_seq, ct_key " . $sql_limits);
                    while ($row = sqlFetchArray($res)) {
                        writeCTLine($row);
                    }
                    for ($i = 0; $i < 3; ++$i) {
                        writeCTLine([]);
                    }
                } elseif ($list_id == 'issue_types') {
                    $res = sqlStatement("SELECT count(*) as total_rows FROM issue_types ORDER BY category, ordering");
                    $total_rows = sqlFetchArray($res)["total_rows"];

                    $res = sqlStatement("SELECT * FROM issue_types " .
                        "ORDER BY category, ordering " . $sql_limits);
                    while ($row = sqlFetchArray($res)) {
                        writeITLine($row);
                    }
                    for ($i = 0; $i < 3; ++$i) {
                        writeITLine([]);
                    }
                } else {
                    $res = sqlStatement("SELECT count(*) as total_rows
                         FROM list_options AS lo
                         RIGHT JOIN list_options as lo2 on lo2.option_id = lo.list_id AND lo2.list_id = 'lists' AND lo2.edit_options = 1
                         WHERE lo.list_id = ? AND lo.edit_options = 1", [$list_id]);
                    $total_rows = sqlFetchArray($res)["total_rows"];


                    $res = sqlStatement("SELECT lo.*
                         FROM list_options AS lo
                         RIGHT JOIN list_options as lo2 on lo2.option_id = lo.list_id AND lo2.list_id = 'lists' AND lo2.edit_options = 1
                         WHERE lo.list_id = ? AND lo.edit_options = 1
                         ORDER BY seq,title " . $sql_limits, [$list_id]);

                    while ($row = sqlFetchArray($res)) {
                        writeOptionLine(
                            $row['option_id'],
                            is_string($row['title'] ?? null) ? $row['title'] : '',
                            $row['seq'],
                            $row['is_default'],
                            $row['option_value'],
                            $row['mapping'],
                            $row['notes'],
                            $row['codes'],
                            $row['toggle_setting_1'],
                            $row['toggle_setting_2'],
                            $row['activity'],
                            $row['subtype']
                        );
                    }
                    for ($i = 0; $i < 3; ++$i) {
                        writeOptionLine('', '', '', '', 0);
                    }
                }
            }
            ?>
            </tbody>
        </table>

        <?php if ($list_id == 'immunizations') { ?>
            <p> <?php echo xlt('Is it ok to map these CVX codes to already existent immunizations?') ?>
                <input type='checkbox' name='ok_map_cvx_codes' id='ok_map_cvx_codes' value='1' />
            </p>
        <?php } // end if($list_id == 'immunizations') ?>

        <p>
            <button type="submit" name='form_save' id='form_save' class="btn btn-secondary btn-save"><?php echo xlt('Save'); ?></button>
        </p>

        <input type='hidden' name='form_checksum' value='<?php echo attr(listChecksum($list_id)); ?>' />
        <input type='hidden' name='form_submitted' id='form_submitted' value='false'>
    </form>
    <div class="modal fade" id="modal-new-list" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <form action="edit_list.php" method="post" class="form">
                    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                    <div class="modal-header">
                        <h4 class="modal-title"><?php echo xlt('New List'); ?></h4>
                        <button type="button" class="close" data-dismiss="modal" aria-label="<?php echo xla('Close'); ?>"><i class="fa fa-times" aria-hidden="true"></i></button>
                    </div>
                    <div class="modal-body">
                        <label for="newlistname" class="control-label"><?php echo xlt('List Name'); ?></label>
                        <input type="text" size="20" class="form-control" maxlength="100" name="newlistname" id="newlistname" />
                        <input type="hidden" name="formaction" value="addlist">

                    </div>
                    <div class="modal-footer text-right">
                        <button type="submit" class="btn btn-secondary btn-save"><?php echo xlt('Save'); ?></button>
                        <button type="button" class="btn btn-link btn-cancel" data-dismiss="modal"><?php echo xlt('Cancel'); ?></button>
                    </div>
                </form>
            </div><!-- /.modal-content -->
        </div><!-- /.modal-dialog -->
    </div><!-- /.modal #modal-new-list -->
    <script>
        // jQuery stuff to make the page a little easier to use

        $(function () {
            $("#form_save").click(function (e) {
                e.preventDefault();
                SaveChanges();
            });
            $("#list_id").change(function () {
                $("#list_from").val(1);
                $("#list_to").val('');

                $('#theform').submit();
            });

            $(".newlist").click(function () {
                NewList(this);
            });
            $(".savenewlist").click(function () {
                SaveNewList(this);
            });
            $(".deletelist").click(function () {
                DeleteList(this);
            });

            var totalRecords = '<?php echo attr($res->_numOfRows);?>';
            var totalRecordDiv = $('#total-record');
            if (totalRecordDiv) {
                totalRecordDiv.text("<?php echo xlt("Showing items"); ?>: <?php echo($list_to > 0 ? attr($list_from + 1) . " - " . attr($list_to) : attr($res->_numOfRows));?> of <?php echo attr($total_rows);?>");
            }

            var queryParams = getQueryStringAsObject();
            var listIdCont = null;
            if (typeof queryParams['list_id_container'] !== 'undefined') {
                listIdCont = queryParams['list_id_container'];
            }


            if (totalRecords >= <?php echo attr($records_per_page);?> || listIdCont != null || $("#list_to").val() > 0) {
                $(".blck-filter").show();
            }

            //prevent Enter button press on filter
            $('.blck-filter').on('keyup keypress', function (e) {
                var keyCode = e.keyCode || e.which;
                if (keyCode == 13) {
                    return false;
                }
            });

            var SaveChanges = function () {
                $("#formaction").val("save");
                // $('#theform').submit();
                mysubmit();
            };

            // show the DIV to create a new list
            var NewList = function (btnObj) {
                // show the field details DIV
                $('#newlistdetail').css('visibility', 'visible');
                $('#newlistdetail').css('display', 'block');
                $(btnObj).parent().append($("#newlistdetail"));
                $('#newlistdetail > #newlistname').focus();
            };
            // save the new list
            var SaveNewList = function () {
                // the list name can only have letters, numbers, spaces and underscores
                // AND it cannot start with a number
                if ($("#newlistname").val().match(/^\d+/)) {
                    alert(<?php echo xlj('List names cannot start with numbers.'); ?>);
                    return false;
                }
                var validname = $("#newlistname").val().replace(/[^A-za-z0-9 -]/g, "_"); // match any non-word characters and replace them
                if (validname != $("#newlistname").val()) {
                    if (!confirm(<?php echo xlj('Your list name has been changed to meet naming requirements.'); ?> +'\n' + <?php echo xlj('Please compare the new name'); ?> +', \'' + validname + '\' ' + <?php echo xlj('with the old name'); ?> +', \'' + $("#newlistname").val() + '\'.\n' + <?php echo xlj('Do you wish to continue with the new name?'); ?>)) {
                        return false;
                    }
                }
                $("#newlistname").val(validname);

                // submit the form to add a new field to a specific group
                $("#formaction").val("addlist");
                $("#theform").submit();
            };
            // actually delete an entire list from the database
            var DeleteList = function (btnObj) {
                var listid = $(btnObj).attr("id");
                if (confirm(<?php echo xlj('WARNING'); ?> +' - ' + <?php echo xlj('This action cannot be undone.'); ?> +'\n' + <?php echo xlj('Are you sure you wish to delete the entire list'); ?> +'(' + listid + ")?")) {
                    // submit the form to add a new field to a specific group
                    $("#formaction").val("deletelist");
                    $("#deletelistname").val(listid);
                    $("#theform").submit();
                }
            };
            // save was successful, so show the success alert
            let formSubmittedElement = document.getElementById('form_submitted');
            if (formSubmittedElement) {
                // Check if the form was successfully submitted
                if (formSubmittedElement.value === 'true') {
                    let msg = jsText('List submitted and saved successfully!');
                    asyncAlertMsg(msg, 5000, 'success');
                }
            } else {
                console.error("The element with id 'form_submitted' does not exist.");
            }
        });

        function getQueryStringAsObject() {
            var paramsString = document.URL.split('?');
            var paramsFull = (paramsString.length > 1) ? paramsString[1].split('&') : [];
            var listIdCont = null;
            var queryParameter;
            var resObject = {};
            for (var i = 0; i < paramsFull.length; i++) {
                queryParameter = paramsFull[i].split('=');
                resObject[queryParameter[0]] = queryParameter[1];
            }
            return resObject;
        }

        <?php
        if (!empty($_POST['formaction']) && !$alertmsg) {
            echo "document.getElementById('form_submitted').value = 'true';";
            $savedFlag = false;
        }

        if ($alertmsg) {
            echo "alert(" . js_escape($alertmsg) . ");\n";
        }
        ?>
    </script>
</body>
</html>
