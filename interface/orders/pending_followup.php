<?php

/**
 * pending followup
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;

// Lab results across patients, so require what the menu entry does: patients/lab.
if (! AclMain::aclCheckCore('patients', 'lab')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for patients/lab: Pending Followup from Results', xl('Pending Followup from Results'));
}

$facilityService = new FacilityService();

/**
 * Render a line item for the pending follow-up html table.
 */
function pendingFollowupLineItem(array $row, string $codetype, string $code): void
{
    $code_types = CodeTypeRegistry::codeTypes();

    $provname = $row['provider_lname'];
    if (!empty($row['provider_fname'])) {
        $provname .= ', ' . $row['provider_fname'];
        if (!empty($row['provider_mname'])) {
            $provname .= ' ' . $row['provider_mname'];
        }
    }

    $crow = sqlQuery("SELECT code_text FROM codes WHERE " .
    "code_type = ? AND " .
    "code = ? LIMIT 1", [$code_types[$codetype]['id'], $code]);
    $code_text = $crow['code_text'];

    if ($_POST['form_csvexport']) {
        echo csvEscape($row['patient_name'  ]) . ',';
        echo csvEscape($row['pubpid'        ]) . ',';
        echo csvEscape($row['date_ordered'  ]) . ',';
        echo csvEscape($row['procedure_name']) . ',';
        echo csvEscape($provname) . ',';
        echo csvEscape($code) . ',';
        echo csvEscape($code_text) . "\n";
    } else {
        ?>
   <tr>
    <td class="detail"><?php echo text($row['patient_name'  ]); ?></td>
    <td class="detail"><?php echo text($row['pubpid'        ]); ?></td>
    <td class="detail"><?php echo text($row['date_ordered'  ]); ?></td>
    <td class="detail"><?php echo text($row['procedure_name']); ?></td>
    <td class="detail"><?php echo text($provname);              ?></td>
    <td class="detail"><?php echo text($code);                  ?></td>
    <td class="detail"><?php echo text($code_text);             ?></td>
 </tr>
        <?php
    } // End not csv export
}

$form_from_date = fixDate($_POST['form_from_date'], date('Y-m-d'));
$form_to_date   = fixDate($_POST['form_to_date'], date('Y-m-d'));
$form_facility  = $_POST['form_facility'];

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if ($_POST['form_csvexport']) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    header("Pragma: public");
    header("Expires: 0");
    header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
    header("Content-Type: application/force-download");
    header("Content-Disposition: attachment; filename=pending_followup.csv");
    header("Content-Description: File Transfer");
  // CSV headers:
    echo xlc('Patient') . ',';
    echo xlc('ID') . ',';
    echo xlc('Ordered') . ',';
    echo xlc('Procedure') . ',';
    echo xlc('Provider') . ',';
    echo xlc('Code') . ',';
    echo xlc('Service') . "\n";
} else { // not export
    ?>
<html>
<head>

    <?php Header::setupHeader(['datetime-picker']); ?>

<title><?php echo xlt('Pending Followup from Results') ?></title>

<script>
    $(function () {
        var win = top.printLogSetup ? top : opener.top;
        win.printLogSetup(document.getElementById('printbutton'));

        $('.datepicker').datetimepicker({
            <?php $datetimepicker_timepicker = false; ?>
            <?php $datetimepicker_showseconds = false; ?>
            <?php $datetimepicker_formatInput = false; ?>
            <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
            <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
        });
    });
</script>

</head>

<body leftmargin='0' topmargin='0' marginwidth='0' marginheight='0'>
<center>

<h2><?php echo xlt('Pending Followup from Results')?></h2>

<form method='post' action='pending_followup.php' onsubmit='return top.restoreSession()'>
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

<table border='0' cellpadding='3'>

 <tr>
  <td>
    <?php
  // Build a drop-down list of facilities.
  //
    $fres = $facilityService->getAllFacility();
    echo "   <select name='form_facility'>\n";
    echo "    <option value=''>-- All Facilities --\n";
    foreach ($fres as $frow) {
        $facid = $frow['id'];
        echo "    <option value='" . attr($facid) . "'";
        if ($facid == $form_facility) {
            echo " selected";
        }

        echo ">" . text($frow['name']) . "\n";
    }

    echo "   </select>\n";
    ?>
   &nbsp;<?php echo xlt('From:'); ?>
   <input type='text' class='datepicker' name='form_from_date' id="form_from_date" size='10' value='<?php echo attr($form_from_date); ?>'
    title='yyyy-mm-dd'>

   &nbsp;<?php echo xlt('To{{Range}}'); ?>:
   <input type='text' class='datepicker' name='form_to_date' id="form_to_date" size='10' value='<?php echo attr($form_to_date); ?>'
    title='yyyy-mm-dd'>
   &nbsp;
   <input type='submit' name='form_refresh' value="<?php echo xla('Refresh') ?>">
   &nbsp;
   <input type='submit' name='form_csvexport' value="<?php echo xla('Export to CSV') ?>">
   &nbsp;
   <input type='button' value='<?php echo xla('Print'); ?>' id='printbutton' />
  </td>
 </tr>

 <tr>
  <td height="1">
  </td>
 </tr>

</table>

<table border='0' cellpadding='1' cellspacing='2' width='98%'>
 <tr bgcolor="#dddddd">
  <td class="dehead"><?php echo xlt('Patient') ?></td>
  <td class="dehead"><?php echo xlt('ID') ?></td>
  <td class="dehead"><?php echo xlt('Ordered') ?></td>
  <td class="dehead"><?php echo xlt('Procedure') ?></td>
  <td class="dehead"><?php echo xlt('Provider') ?></td>
  <td class="dehead"><?php echo xlt('Code') ?></td>
  <td class="dehead"><?php echo xlt('Service') ?></td>
 </tr>
    <?php
} // end not export

// If generating a report.
//
if ($_POST['form_refresh'] || $_POST['form_csvexport']) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    $sqlBindArray = [];

    $from_date = $form_from_date;
    $to_date   = $form_to_date;

    // DISTINCT because a lab may define the same result code more than once, which would
    // list one pending follow-up twice. MySQL 8 then needs every ORDER BY column selected.
    $query = <<<'SQL'
        SELECT DISTINCT
            po.patient_id,
            po.encounter_id,
            po.date_ordered,
            po.procedure_order_id,
            pd.pubpid,
            pd.lname,
            pd.fname,
            pd.mname,
            CONCAT(pd.lname, ', ', pd.fname, ' ', pd.mname) AS patient_name,
            pc.procedure_name AS procedure_name,
            pts.related_code,
            u1.lname AS provider_lname,
            u1.fname AS provider_fname,
            u1.mname AS provider_mname,
            pr.procedure_report_id,
            pr.date_report,
            pr.report_status
        FROM procedure_order AS po
        JOIN
            form_encounter AS fe
            ON fe.pid = po.patient_id AND fe.encounter = po.encounter_id
        JOIN patient_data AS pd ON pd.pid = po.patient_id
        JOIN procedure_order_code AS pc ON pc.procedure_order_id = po.procedure_order_id
        JOIN procedure_report AS pr
            ON
                pr.procedure_order_id = po.procedure_order_id
                AND pr.procedure_order_seq = pc.procedure_order_seq
        JOIN procedure_result AS ps
            ON
                ps.procedure_report_id = pr.procedure_report_id
                AND ps.abnormal != '' AND ps.abnormal != 'no'
        JOIN procedure_type AS pts
            ON
                pts.lab_id = po.lab_id AND pts.procedure_code = ps.result_code
                AND pts.procedure_type LIKE 'res%' AND pts.related_code != ''
        LEFT JOIN users AS u1 ON u1.id = po.provider_id
        WHERE po.date_ordered >= ? AND po.date_ordered <= ?
        SQL;

    array_push($sqlBindArray, $from_date, $to_date);

    if ($form_facility) {
        $query .= " AND fe.facility_id = ?";
        $sqlBindArray[] = $form_facility;
    }

    $query .= " ORDER BY pd.lname, pd.fname, pd.mname, po.patient_id, " .
    "po.date_ordered, po.procedure_order_id";

    $rows = QueryUtils::fetchRecords($query, $sqlBindArray);
    foreach ($rows as $row) {
        $patient_id = $row['patient_id'];
        $date_ordered = $row['date_ordered'];

        $relcodes = explode(';', (string) $row['related_code']);
        foreach ($relcodes as $codestring) {
            if ($codestring === '') {
                continue;
            }

            [$codetype, $code] = explode(':', $codestring);

            $brow = sqlQuery("SELECT count(*) AS count " .
            "FROM billing AS b, form_encounter AS fe WHERE " .
            "b.pid = ? AND " .
            "b.code_type = ? AND " .
            "b.code = ? AND " .
            "b.activity = 1 AND " .
            "fe.pid = b.pid AND fe.encounter = b.encounter AND " .
            "fe.date >= ?", [$patient_id, $codetype, $code, $date_ordered . ' 00:00:00']);

            // If there was such a service, then this followup is not pending.
            if (!empty($brow['count'])) {
                continue;
            }

            pendingFollowupLineItem($row, $codetype, $code);
        }
    }
} // end report generation

if (! $_POST['form_csvexport']) {
    ?>

</table>
</form>
</center>
</body>
</html>
    <?php
} // End not csv export
?>
