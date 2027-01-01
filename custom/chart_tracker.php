<?php

/**
 * The Chart Tracker feature facilitates the old traditional paper charts updates.
 * This feature requires a new list:
 * <pre>
 *   INSERT INTO list_options VALUES ('lists','chartloc','Chart Storage Locations',51,0,0);
 * </pre>
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Rod Roark <rod@sunsetsystems.com>
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @author  Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2008-2012 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2011-2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017 Roberto Vasquez <robertogagliotta@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../interface/globals.php");
require_once("$srcdir/options.inc.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Services\UserService;
use OpenEMR\Services\Utils\DateFormatterUtils;

if (!AclMain::aclCheckCore('patients', 'appt')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/appt: Chart Tracker", xl("Chart Tracker"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$form_newid   = trim(InputString::of(CurrentRequest::get()->request, 'form_newid') ?? '');
$form_curpid  = trim(InputString::of(CurrentRequest::get()->request, 'form_curpid') ?? '');
$form_curid   = trim(InputString::of(CurrentRequest::get()->request, 'form_curid') ?? '');
$form_newloc  = trim(InputString::of(CurrentRequest::get()->request, 'form_newloc') ?? '');
$form_newuser = trim(InputString::of(CurrentRequest::get()->request, 'form_newuser') ?? '');

if ($form_newuser) {
    $form_newloc = '';
} else {
    $form_newuser = 0;
}
?>
<html>

<head>
<?php Header::setupHeader(); ?>
<title><?php echo xlt('Chart Tracker'); ?></title>

<script>

function locationSelect() {
 var f = document.forms[0];
 var i = f.form_newloc.selectedIndex;
 if (i > 0) {
  f.form_newuser.selectedIndex = 0;
 }
}

function userSelect() {
 var f = document.forms[0];
 var i = f.form_newuser.selectedIndex;
 if (i > 0) {
  f.form_newloc.selectedIndex = 0;
 }
}

</script>

</head>

<body class="body_top">
<div class="container">

    <div class="row">
        <div class="col-12">
            <h1><?php echo xlt('Chart Tracker'); ?></h1>
         </div>
    </div>

<form method='post' action='chart_tracker.php' class='form-horizontal' onsubmit='return top.restoreSession()'>
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

<?php
// This is the place for status messages.

if ($form_newloc || $form_newuser) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/appt write: Chart Tracker", xl("Chart Tracker"));
    }
    sqlStatement("INSERT INTO `chart_tracker` (`ct_pid`, `ct_when`, `ct_userid`, `ct_location`) VALUES (?, NOW(), ?, ?)", [$form_curpid, $form_newuser, $form_newloc]);
    echo "<div class='alert alert-success'>" . xlt('Save Successful for chart ID') . " " . "'" . text($form_curid) . "'.</div>";
}

$row = [];

if ($form_newid) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    // Find out where the chart is now.
    $query = "SELECT pd.pid, pd.pubpid, pd.fname, pd.mname, pd.lname, " .
    "pd.ss, pd.DOB, ct.ct_userid, ct.ct_location, ct.ct_when " .
    "FROM patient_data AS pd " .
    "LEFT OUTER JOIN chart_tracker AS ct ON ct.ct_pid = pd.pid " .
    "WHERE pd.pubpid = ? " .
    "ORDER BY pd.pid ASC, ct.ct_when DESC LIMIT 1";
    $row = sqlQuery($query, [$form_newid]);
    if (empty($row)) {
        echo "<div class='alert alert-danger'>" . xlt('Chart ID') . " " . "'" . text($form_newid) . "' " . xlt('not found') . "!</div>";
    }
}
?>

<?php
if (!empty($row)) {
    $userService = new UserService();
    $ct_userid   = $row['ct_userid'];
    $ct_location = $row['ct_location'];
    $current_location = xlt('Unassigned');
    if ($ct_userid) {
        $user = $userService->getUser($ct_userid);
        if ($user === false) {
            throw new \RuntimeException("User not found for ct_userid: " . json_encode($ct_userid));
        }
        $current_location = text($user['lname'] . ", " . $user['fname'] . " " . $user['mname'] . " " . DateFormatterUtils::oeFormatDateTime($row['ct_when'], "global", true));
    } elseif ($ct_location) {
        $current_location = generate_display_field(['data_type' => '1','list_id' => 'chartloc'], $ct_location);
    }
    ?>

    <div class="row">
        <div class="col-sm-6 jumbotron jumbotron-fluid p-3">
            <div class="form-row">
                <label for="form_pat_id" class='col-form-label col-sm-3'><?php echo xlt('Patient ID') . ":"; ?></label>
                <div class='col-sm-9'>
                    <p class="form-control-static"><?php echo text($row['pid']) ?></p>
                    <input type='hidden' name='form_curpid' value='<?php echo attr($row['pid']); ?>'  />
                    <input type='hidden' name='form_curid' value='<?php echo attr($row['pubpid']); ?>' />
                </div>
            </div>
            <div class="form-row">
                <label for="form_pat_id" class='col-form-label col-sm-3'><?php echo xlt('Name') . ":"; ?></label>
                <div class='col-sm-9'>
                    <p class="form-control-static"><?php echo text($row['lname'] . ", " . $row['fname'] . " " . $row['mname']) ?></p>
                </div>
            </div>
            <div class="form-row">
                <label for="form_pat_id" class='col-form-label col-sm-3'><?php echo xlt('DOB') . ":"; ?></label>
                <div class='col-sm-9'>
                    <p class="form-control-static"><?php echo text(oeFormatShortDate($row['DOB'])) ?></p>
                </div>
              </div>
            <div class="form-row">
                <label for="form_pat_id" class='col-form-label col-sm-3'><?php echo xlt('SSN') . ":"; ?></label>
                <div class='col-sm-9'>
                    <p class="form-control-static"><?php echo text($row['ss']) ?></p>
                </div>
            </div>
            <div class="form-row">
                <label for="form_pat_id" class='col-form-label col-sm-3'><?php echo xlt('Current Location') . ":"; ?></label>
                <div class='col-sm-9'>
                    <p class="form-control-static"><?php echo text($current_location) ?></p>
                </div>
            </div>
            <div class="form-row">
                <label for="form_curr_loc" class='col-form-label col-sm-3'><?php echo xlt('Check In To') . ":"; ?></label>
                <div class='col-sm-9'>
                    <?php generate_form_field(['data_type' => 1,'field_id' => 'newloc','list_id' => 'chartloc','empty_title' => ''], ''); ?>
                </div>
            </div>
            <div class="form-row">
                <label for="form_out_to" class='col-form-label col-sm-3'><?php echo xlt('Our Out To') . ":"; ?></label>
                <div class='col-sm-9'>
                    <select name='form_newuser' class='form-control' onchange='userSelect()'>
                        <option value=''></option>
                        <?php
                        $users = $userService->getActiveUsers();

                        foreach ($users as $activeUser) {
                            echo "    <option value='" . attr($activeUser['id']) . "'";
                            echo ">" . text($activeUser['lname']) . ', ' . text($activeUser['fname']) . ' ' . text($activeUser['mname']) .
                            "</option>\n";
                        }
                        ?>
                    </select>
                </div>
            </div>
        <div class="form-row">
            <div class="offset-sm-3 col-sm-9">
                    <button type='submit' class='btn btn-secondary btn-save' name='form_save'><?php echo xlt("Save"); ?></button>
            </div>
        </div>
    </div>


    <?php
}
?>
        <div class="col-sm-6 jumbotron jumbotron-fluid p-3">
            <div class="form-row">
                <label for='form_newid' class='col-form-label col-sm-3'><?php echo xlt('New Patient ID') . ":"; ?></label>
                <div class='col-sm-9'>
                    <input type='text' name='form_newid' id='form_newid' class='form-control' title='<?php echo xla('Type or scan the patient identifier here'); ?>' />
                </div>
            </div>
            <div class="form-row">
                <div class='offset-sm-3 col-sm-9'>
                    <button type='submit' class='btn btn-secondary btn-search' name='form_lookup'><?php echo xlt("Look Up"); ?></button>
                </div>
            </div>
        </div>
        </div>
</form>

</div>

</body>
</html>
