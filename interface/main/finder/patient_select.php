<?php

/**
 * Patient selector screen.
 *
 * @package OpenEMR
 * @author Brady Miller <brady.g.miller@gmail.com>
 * @author Michael A. Smith <michael@opencoreemr.com>
 * @copyright (C) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @link https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use OpenEMR\BC\Utilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\PaginationUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\BoundFilter;
use OpenEMR\Events\PatientSelect\PatientSelectFilterEvent;

require_once(OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

$report_id = 0;
$itemized_test_id = 0;
$pass_id = "all";
$numerator_label = '';

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$request = CurrentRequest::get();
if ($request->query->count() > 0 || $request->request->count() > 0) {
    $csrfToken = $request->request->has('csrf_token_form')
        ? $request->request->getString('csrf_token_form')
        : $request->query->getString('csrf_token_form');
    if (!CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
        CsrfUtils::csrfNotVerified();
    }
}

if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: Patient Selector", xl("Patient Selector"));
}

$fstart = $_REQUEST['fstart'] ?? 0;
$popup  = empty($_REQUEST['popup']) ? 0 : 1;
$message = $_GET['message'] ?? "";
$from_page = $_REQUEST['from_page'] ?? "";

?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader('opener'); ?>
<style>
form {
    padding: 0px;
    margin: 0px;
}

#searchCriteria {
    text-align: center;
    width: 100%;
    font-size: 0.8rem;
    background-color: var(--gray300);
    font-weight: bold;
    padding: 3px;
}

#searchResultsHeader {
    width: 100%;
    background-color: var(--gray);
}

#searchResultsHeader table {
    width: 96%;  /* not 100% because the 'searchResults' table has a scrollbar */
    border-collapse: collapse;
}

#searchResultsHeader th {
    font-size: 0.7rem;
}

#searchResults {
    width: 100%;
    height: 80%;
    overflow: auto;
}

.srName {
    width: 12%;
}

.srGender {
    width: 5%;
}

.srDOB {
    width: 8%;
}

.srID,
.srPID {
    width: 7%;
}

.srNumEnc,
.srNumDays,
.srDateLast,
.srDateNext,
.srPhone,
.srSS {
    width: 11%;
}

.srMisc {
    width: 10%;
}

#searchResults table {
    width: 100%;
    border-collapse: collapse;
    background-color: var(--white);
}

#searchResults tr {
    cursor: pointer;
}

#searchResults td {
    font-size: 0.7rem;
    border-bottom: 1px solid var(--gray200);
}

.billing {
    color: var(--danger);
    font-weight: bold;
}
.highlight {
    background-color: var(--primary);
    color: var(--white);
}
</style>

<?php if ($popup) { ?>
    <?php echo Header::setupAssets(['topdialog']); ?>
<?php } ?>

<script>
<?php if ($popup) {
    require(OEGlobalsBag::getInstance()->getSrcDir() . "/restoreSession.php");
} ?>
</script>

</head>
<body class="body_top">

<form method='post' action='patient_select.php' name='theform' onsubmit='return top.restoreSession()'>
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

<input type='hidden' name='fstart'  value='<?php echo attr($fstart); ?>' />

<?php
$MAXSHOW = 100; // maximum number of results to display at once

//the maximum number of patient records to display:
$sqllimit = $MAXSHOW;
$given = "*";
$orderby = "lname ASC, fname ASC";

$search_service_code = trim($_POST['search_service_code'] ?? '');
echo "<input type='hidden' name='search_service_code' value='" .
  attr($search_service_code) . "' />\n";

if ($popup) {
    echo "<input type='hidden' name='popup' value='1' />\n";

  // Construct WHERE clause and save search parameters as form fields.
    $sqlBindArray = [];
    $where = "1 = 1";
    $fres = sqlStatement("SELECT * FROM layout_options " .
    "WHERE form_id = 'DEM' AND uor > 0 AND field_id != '' " .
    "ORDER BY group_id, seq");
    while ($frow = sqlFetchArray($fres)) {
        $field_id  = $frow['field_id'];
        if (str_starts_with((string) $field_id, 'em_')) {
            continue;
        }

        $data_type = $frow['data_type'];
        if (!empty($_REQUEST[$field_id])) {
            $value = trim((string) $_REQUEST[$field_id]);
            if ($field_id == 'pid') {
                $where .= " AND " . escape_sql_column_name($field_id, ['patient_data']) . " = ?";
                $sqlBindArray[] = $value;
            } elseif ($field_id == 'pubpid') {
                $where .= " AND " . escape_sql_column_name($field_id, ['patient_data']) . " LIKE ?";
                $sqlBindArray[] = $value;
                //for 'date' field
            } elseif ($data_type == 4) {
                $where .= " AND " . escape_sql_column_name($field_id, ['patient_data']) . " LIKE ?";
                $sqlBindArray[] = DateToYYYYMMDD($value);
            } else {
                $where .= " AND " . escape_sql_column_name($field_id, ['patient_data']) . " LIKE ?";
                $sqlBindArray[] = $value . "%";
            }

            echo "<input type='hidden' name='" . attr($field_id) .
            "' value='" . attr($value) . "' />\n";
        }
    }

  // If a non-empty service code was given, then restrict to patients who
  // have been provided that service.  Since the code is used in a LIKE
  // clause, % and _ wildcards are supported.
    if ($search_service_code) {
        $where .=
        " AND ( SELECT COUNT(*) FROM billing AS b WHERE " .
        "b.pid = patient_data.pid AND " .
        "b.activity = 1 AND " .
        "b.code_type != 'COPAY' AND " .
        "b.code LIKE ? " .
        ") > 0";
        $sqlBindArray[] = $search_service_code;
    }

    // Custom filtering which enables module developer to filter patients out of search
    $patientSelectFilterEvent = new PatientSelectFilterEvent(new BoundFilter());
    OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($patientSelectFilterEvent, PatientSelectFilterEvent::EVENT_HANDLE);
    $boundFilter = $patientSelectFilterEvent->getBoundFilter();
    $sqlBindArray = array_merge($boundFilter->getBoundValues(), $sqlBindArray);
    $customWhere = $boundFilter->getFilterClause();

    $where = "$customWhere AND $where";

    $sql = "SELECT $given FROM patient_data " .
    "WHERE $where ORDER BY $orderby LIMIT ? OFFSET ?";

    // snapshot for the count query, before LIMIT/OFFSET binds are added
    $countBindArray = $sqlBindArray;

    $sqlBindArray[] = $sqllimit;
    $sqlBindArray[] = (is_numeric($fstart) ? (int) $fstart : 0);
    $rez = sqlStatement($sql, $sqlBindArray);
    $result = [];
    while ($row = sqlFetchArray($rez)) {
        $result[] = $row;
    }

    _set_patient_inc_count($sqllimit, count($result), $where, $countBindArray);
} elseif ($from_page == "cdr_report") {
  // Collect setting from cdr report
    echo "<input type='hidden' name='from_page' value='" . attr($from_page) . "' />\n";
    $report_id = $_REQUEST['report_id'] ?? 0;
    echo "<input type='hidden' name='report_id' value='" . attr($report_id) . "' />\n";
    $itemized_test_id = $_REQUEST['itemized_test_id'] ?? 0;
    echo "<input type='hidden' name='itemized_test_id' value='" . attr($itemized_test_id) . "' />\n";
    $numerator_label = $_REQUEST['numerator_label'] ?? '';
    echo "<input type='hidden' name='numerator_label' value='" . attr($numerator_label) . "' />\n";
    $pass_id = $_REQUEST['pass_id'] ?? "all";
    echo "<input type='hidden' name='pass_id' value='" . attr($pass_id) . "' />\n";
    $print_patients = $_REQUEST['print_patients'] ?? 0;
    echo "<input type='hidden' name='print_patients' value='" . attr($print_patients) . "' />\n";

  // Collect patient listing from cdr report
    if ($print_patients) {
        // collect entire listing for printing
        $result = collectItemizedPatientsCdrReport($report_id, $itemized_test_id, $pass_id, $numerator_label);
        OEGlobalsBag::getInstance()->set('PATIENT_INC_COUNT', count($result));
        $MAXSHOW = OEGlobalsBag::getInstance()->get('PATIENT_INC_COUNT');
    } else {
        // collect the total listing count
        OEGlobalsBag::getInstance()->set('PATIENT_INC_COUNT', collectItemizedPatientsCdrReport($report_id, $itemized_test_id, $pass_id, $numerator_label, true));
        // then just collect applicable list for pagination
        $result = collectItemizedPatientsCdrReport($report_id, $itemized_test_id, $pass_id, $numerator_label, false, $sqllimit, $fstart);
    }
} else {
    $patient = $_REQUEST['patient'];
    $findBy  = $_REQUEST['findBy'];
    $searchFields = $_REQUEST['searchFields'];

    echo "<input type='hidden' name='patient' value='" . attr($patient) . "' />\n";
    echo "<input type='hidden' name='findBy'  value='" . attr($findBy) . "' />\n";

    $result = match ($findBy) {
        "Last" => getPatientLnames($patient, $given, $orderby, $sqllimit, $fstart),
        "ID" => getPatientId($patient, $given, "id ASC, " . $orderby, $sqllimit, $fstart),
        "DOB" => getPatientDOB(DateToYYYYMMDD($patient), $given, "DOB ASC, " . $orderby, $sqllimit, $fstart),
        "SSN" => getPatientSSN($patient, $given, "ss ASC, " . $orderby, $sqllimit, $fstart),
        "Phone" => getPatientPhone($patient, $given, $orderby, $sqllimit, $fstart),
        "Any" => getByPatientDemographics($patient, $given, $orderby, $sqllimit, $fstart),
        "Filter" => getByPatientDemographicsFilter(
            $searchFields,
            $patient,
            $given,
            $orderby,
            $sqllimit,
            $fstart,
            $search_service_code
        ),
        default => [],
    };
}
?>

</form>

<table class="w-100 border-0" cellpadding='5' cellspacing='0'>
 <tr>
  <td class='text'>
    <?php if ($from_page == "cdr_report") { ?>
   <a href='../../reports/cqm.php?report_id=<?php echo attr_url($report_id); ?>' class='btn btn-secondary' onclick='top.restoreSession()'><span><?php echo xlt("Return To Report Results"); ?></span></a>
    <?php } else { ?>
   <a href="./patient_select_help.php" target=_new onclick='top.restoreSession()'>[<?php echo xlt('Help'); ?>]&nbsp;</a>
    <?php } ?>
  </td>
  <td class='text' align='center'>
<?php if ($message) {
    echo "<span class='text-danger'>" . text($message) . "</span>\n";
} ?>
  </td>
  <td>
    <?php if ($from_page == "cdr_report") { ?>
        <?php echo "<a href='patient_select.php?from_page=cdr_report&pass_id=" . attr_url($pass_id) . "&report_id=" . attr_url($report_id) . "&itemized_test_id=" . attr_url($itemized_test_id) . "&numerator_label=" . attr_url($row['numerator_label'] ?? '') . "&print_patients=1&csrf_token_form=" . CsrfUtils::collectCsrfToken(session: $session) . "' class='btn btn-primary' onclick='top.restoreSession()'><span>" . xlt("Print Entire Listing") . "</span></a>"; ?>
    <?php } ?> &nbsp;
  </td>
  <td class='text' align='right'><?php
    $paginator = new PaginationUtils();
    echo $paginator->render(
        offset: $fstart,
        pageSize: $MAXSHOW,
        totalCount: OEGlobalsBag::getInstance()->get('PATIENT_INC_COUNT'),
        filename: basename(__FILE__),
        onclick: 'top.restoreSession()'
    );
    echo '</td></tr><tr>';
    if ($from_page === "cdr_report") {
        echo "<td colspan='6' class='text'>";
        echo "<strong>";
        $passMap = [
            "fail" => "Failed Patients",
            "pass" => "Passed Patients",
            "exclude" => "Excluded Patients",
        ];
        echo xlt($passMap[$pass_id] ?? "All Patients");
        echo "</strong>";
        echo " - ";
        echo collectItemizedRuleDisplayTitle($report_id, $itemized_test_id, $numerator_label);
        echo "</td>";
    } ?>
  </tr>
</table>

<div id="searchResultsHeader" class="head">
<table>
<tr>
<th class="srName"><?php echo xlt('Name'); ?></th>
<th class="srGender"><?php echo xlt('Sex'); ?></th>
<th class="srPhone"><?php echo xlt('Phone'); ?></th>
<th class="srSS"><?php echo xlt('SS'); ?></th>
<th class="srDOB"><?php echo xlt('DOB'); ?></th>
<th class="srID"><?php echo xlt('ID'); ?></th>

<?php if (empty(OEGlobalsBag::getInstance()->get('patient_search_results_style'))) { ?>
<th class="srPID"><?php echo xlt('PID'); ?></th>
<th class="srNumEnc"><?php echo xlt('[Number Of Encounters]'); ?></th>
<th class="srNumDays"><?php echo xlt('[Days Since Last Encounter]'); ?></th>
<th class="srDateLast"><?php echo xlt('[Date of Last Encounter]'); ?></th>
<th class="srDateNext">
    <?php
    $add_days = 90;
    if (!$popup && preg_match('/^(\d+)\s*(.*)/', ($patient ?? ''), $matches) > 0) {
        $add_days = $matches[1];
        $patient = $matches[2];
    }
    ?>
[<?php echo attr($add_days);?> <?php echo xlt('Days From Last Encounter'); ?>]
</th>

    <?php
} else {
  // Alternate patient search results style; this gets address plus other
  // fields that are mandatory, up to a limit of 5.
    $extracols = [];
    $tres = sqlStatement("SELECT * FROM layout_options " .
    "WHERE form_id = 'DEM' AND ( uor > 1 AND field_id != '' " .
    "OR uor > 0 AND field_id = 'street' ) AND " .
    "field_id NOT LIKE '_name' AND " .
    "field_id NOT LIKE 'phone%' AND " .
    "field_id NOT LIKE 'title' AND " .
    "field_id NOT LIKE 'ss' AND " .
    "field_id NOT LIKE 'DOB' AND " .
    "field_id NOT LIKE 'pubpid' " .
    "ORDER BY group_id, seq LIMIT 5");
    while ($trow = sqlFetchArray($tres)) {
        $extracols[$trow['field_id']] = $trow;
        echo "<th class='srMisc'>" . xlt($trow['title']) . "</th>\n";
    }
}
?>

</tr>
</table>
</div>

<div id="searchResults">

<table>
<tr>
<?php
if ($result) {
    foreach ($result as $iter) {
        echo "<tr class='oneresult' id='" . attr($iter['pid']) . "'>";
        echo  "<td class='srName'>" . text($iter['lname'] . ", " . $iter['fname']) . "</td>\n";
        echo  "<td class='srGender'>" . text(getListItemTitle("sex", $iter['sex'])) . "</td>\n";
        //other phone number display setup for tooltip
        $phone_biz = '';
        if ($iter["phone_biz"] != "") {
            $phone_biz = " [business phone " . $iter["phone_biz"] . "] ";
        }

        $phone_contact = '';
        if ($iter["phone_contact"] != "") {
            $phone_contact = " [contact phone " . $iter["phone_contact"] . "] ";
        }

        $phone_cell = '';
        if ($iter["phone_cell"] != "") {
            $phone_cell = " [cell phone " . $iter["phone_cell"] . "] ";
        }

        $all_other_phones = $phone_biz . $phone_contact . $phone_cell;
        if ($all_other_phones == '') {
            $all_other_phones = xl('No other phone numbers listed');
        }

        //end of phone number display setup, now display the phone number(s)
        echo "<td class='srPhone' title='" . attr($all_other_phones) . "'>" .
            text($iter['phone_home']) . "</td>\n";

        echo "<td class='srSS'>" . text($iter['ss']) . "</td>";
        if (!Utilities::isDateEmpty($iter["DOB"])) {
            echo "<td class='srDOB'>" . text(oeFormatShortDate($iter['DOB'])) . "</td>";
        } else {
            echo "<td class='srDOB'>&nbsp;</td>";
        }

        echo "<td class='srID'>" . text($iter['pubpid']) . "</td>";

        if (empty(OEGlobalsBag::getInstance()->get('patient_search_results_style'))) {
            echo "<td class='srPID'>" . text($iter['pid']) . "</td>";

          //setup for display of encounter date info
            $encounter_count = 0;
            $day_diff = '';
            $last_date_seen = '';
            $next_appt_date = '';
            $pid = '';

          // calculate date differences based on date of last encounter with billing entries
            $query = "select max(form_encounter.date) as mydate," .
                  " (to_days(current_date())-to_days(max(form_encounter.date))) as day_diff," .
                  " (max(form_encounter.date) + interval " .
                  (int) $add_days .
                  " day) as next_appt, dayname(max(form_encounter.date) + interval " .
                  (int) $add_days .
                  " day) as next_appt_day from form_encounter " .
                  "join billing on billing.encounter = form_encounter.encounter and " .
                  "billing.pid = form_encounter.pid and billing.activity = 1 and " .
                  "billing.code_type not like 'COPAY' where " .
                  "form_encounter.pid = ?";
            $statement = sqlStatement($query, [$iter["pid"]]);
            if ($results = sqlFetchArray($statement)) {
                $last_date_seen = $results['mydate'];
                $day_diff = $results['day_diff'];
                $next_appt_date = xl($results['next_appt_day']) . ', ' . oeFormatShortDate($results['next_appt']);
            }

          // calculate date differences based on date of last encounter regardless of billing
            $query = "select max(form_encounter.date) as mydate," .
                  " (to_days(current_date())-to_days(max(form_encounter.date))) as day_diff," .
                  " (max(form_encounter.date) + interval " .
                  (int) $add_days .
                  " day) as next_appt, dayname(max(form_encounter.date) + interval " .
                  (int) $add_days .
                  " day) as next_appt_day from form_encounter " .
                  " where form_encounter.pid = ?";
            $statement = sqlStatement($query, [$iter["pid"]]);
            if ($results = sqlFetchArray($statement)) {
                $last_date_seen = $results['mydate'];
                $day_diff = $results['day_diff'];
                $next_appt_date = xl($results['next_appt_day']) . ', ' . oeFormatShortDate($results['next_appt']);
            }

          //calculate count of encounters by distinct billing dates with cpt4
          //entries
            $query = "select count(distinct date) as encounter_count " .
                   " from billing " .
                   " where code_type not like 'COPAY' and activity = 1 " .
                   " and pid = ?";
            $statement = sqlStatement($query, [$iter["pid"]]);
            if ($results = sqlFetchArray($statement)) {
                $encounter_count_billed = $results['encounter_count'];
            }

          // calculate count of encounters, regardless of billing
            $query = "select count(date) as encounter_count " .
                      " from form_encounter where " .
                      " pid = ?";
            $statement = sqlStatement($query, [$iter["pid"]]);
            if ($results = sqlFetchArray($statement)) {
                $encounter_count = $results['encounter_count'];
            }

            echo "<td class='srNumEnc'>" . text($encounter_count) . "</td>\n";
            echo "<td class='srNumDay'>" . text($day_diff) . "</td>\n";
            echo "<td class='srDateLast'>" . text(oeFormatShortDate($last_date_seen)) . "</td>\n";
            echo "<td class='srDateNext'>" . text($next_appt_date) . "</td>\n";
        } else { // alternate search results style
            foreach ($extracols as $field_id => $frow) {
                echo "<td class='srMisc'>";
                echo generate_display_field($frow, $iter[$field_id]);

                echo"</td>\n";
            }
        }
    }
}
?>
</table>
</div>  <!-- end searchResults DIV -->

<script>

// jQuery stuff to make the page a little easier to use

$(function () {
    // $("#searchparm").focus();
    $(".oneresult").mouseover(function() { $(this).addClass("highlight"); });
    $(".oneresult").mouseout(function() { $(this).removeClass("highlight"); });
    $(".oneresult").click(function() { SelectPatient(this); });
    // $(".event").dblclick(function() { EditEvent(this); });
    <?php if (isset($print_patients)) { ?>
      var win = top.printLogPrint ? top : opener.top;
      win.printLogPrint(window);
    <?php } ?>
});

var SelectPatient = function (eObj) {

// The layout loads just the demographics frame here, which in turn
// will set the pid and load all the other frames.
    objID = eObj.id;
    var parts = objID.split("~");
    <?php if ($popup) { ?>
        dlgclose("srchDone", parts[0]);
    <?php } else { ?>
        top.restoreSession();
        const params = new URLSearchParams({
            set_pid: parts[0],
            csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
        });
        document.location.href = "../../patient_file/summary/demographics.php?" + params;
    <?php } ?>

    return true;
}

</script>

</body>
</html>
