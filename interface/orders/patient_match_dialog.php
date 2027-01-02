<?php

/**
 * Patient matching and selection dialog.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013-2015 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Header;
use OpenEMR\Services\Procedure\PatientMatchFormKey;
use OpenEMR\Services\Procedure\PatientMatchTokenStore;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Response;

if (!AclMain::aclCheckCore('patients', 'med')) {
    echo ServiceContainer::getTwig()->render(
        'core/unauthorized.html.twig',
        ['pageTitle' => xl('Patient Matching')]
    );
    exit;
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();

try {
    $matchToken = CurrentRequest::get()->query->getString('token');
} catch (BadRequestException) {
    // A client sent the token as an array, such as ?token[]=x.
    (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('Invalid patient match token'));
}
$form_key = '';
$args = [];
if ($matchToken !== '') {
    $resolvedKey = PatientMatchTokenStore::resolve($session, $matchToken);
    if ($resolvedKey === null) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('Invalid patient match token'));
    }
    $form_key = $resolvedKey;
    try {
        $decoded = Json::decode($form_key);
    } catch (\JsonException) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('Invalid patient match key'));
    }
    $args = is_array($decoded) ? $decoded : [];
}
$form_ss = preg_replace('/[^0-9]/', '', (string) ($args['ss'] ?? ''));
$argFname = $args['fname'] ?? '';
$form_fname = is_string($argFname) ? $argFname : '';
$argLname = $args['lname'] ?? '';
$form_lname = is_string($argLname) ? $argLname : '';
$argDOB = $args['DOB'] ?? '';
$form_DOB = is_string($argDOB) ? $argDOB : '';
?>
<!DOCTYPE html>
<html>
<head>
<?php Header::setupHeader(['opener']); ?>
<style>
    .oneResult {
    }
</style>
<script>

    $(function () {
        $(".oneresult").mouseover(function () {
            $(this).addClass("highlight");
        });
        $(".oneresult").mouseout(function () {
            $(this).removeClass("highlight");
        });
    });

    function myRestoreSession() {
        if (top.restoreSession) top.restoreSession(); else opener.top.restoreSession();
        return true;
    }

    function openPatient(ptid) {
        var f = opener.document.forms[0];
        var ename = <?php echo js_escape('select[' . PatientMatchFormKey::encode($form_key) . ']'); ?>;
        if (f[ename]) {
            f[ename].value = ptid;
            window.close();
        }
        else {
            alert(<?php echo xlj('Form element not found'); ?> + ': ' + ename);
        }
    }

</script>
</head>

<body class="body_top">
<form method='post' action='patient_select.php' onsubmit='return myRestoreSession()'>
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
<?php
if ($form_key) {
    $clarr = [];
    $clsql = "0";
// First name.
    if ($form_fname !== '') {
        $clsql .= " + ((fname IS NOT NULL AND fname = ?) * 5)";
        $clarr[] = $form_fname;
    }

// Last name.
    if ($form_lname !== '') {
        $clsql .= " + ((lname IS NOT NULL AND lname = ?) * 5)";
        $clarr[] = $form_lname;
    }

// Birth date.
    if ($form_DOB !== '') {
        $clsql .= " + ((DOB IS NOT NULL AND DOB = ?) * 5)";
        $clarr[] = $form_DOB;
    }

// SSN match is worth a lot and we allow for matching on last 4 digits.
    if (strlen((string) $form_ss) > 3) {
        $clsql .= " + ((ss IS NOT NULL AND ss LIKE ?) * 10)";
        $clarr[] = "%" . $form_ss;
    }

    $sql = "SELECT $clsql AS closeness, " .
        "pid, pubpid, fname, lname, mname, DOB, ss, postal_code, street, " .
        "phone_biz, phone_home, phone_cell, phone_contact, sex " .
        "FROM patient_data " .
        "ORDER BY closeness DESC, lname, fname LIMIT 10";
    $res = sqlStatement($sql, $clarr);
    ?>

    <div id="searchResults">

        <table class="table table-striped table-sm">
            <h5>
                <?php
                echo xlt('Matching for Patient') . ": " .
                    text("$form_lname, $form_fname") . text(" Dob = $form_DOB") .
                    " SS = " . text(($form_ss ?: "unk"))
                ?>
            </h5>
            <tr>
                <th><?php echo xlt('Name'); ?></th>
                <th><?php echo xlt('DOB'); ?></th>
                <th><?php echo xlt('Sex'); ?></th>
                <th><?php echo xlt('Phone'); ?></th>
                <th><?php echo xlt('SS'); ?></th>
                <th><?php echo xlt('Address'); ?></th>
            </tr>

            <?php
            while ($row = sqlFetchArray($res)) {
                if ($row['closeness'] == 0) {
                    continue;
                }

                $phone = $row['phone_biz'];
                if (empty($phone)) {
                    $phone = $row['phone_home'];
                }

                if (empty($phone)) {
                    $phone = $row['phone_cell'];
                }

                if (empty($phone)) {
                    $phone = $row['phone_contact'];
                }

                echo "  <tr class='oneresult'";
                echo ' onclick="openPatient(' . attr_js($row['pid']) . ")\">\n";
                echo "   <td>" . text($row['lname'] . ", " . $row['fname']) . "</td>\n";
                echo "   <td>" . text($row['DOB']) . "</td>\n";
                echo "   <td>" . text(substr((string) $row['sex'], 0, 1)) . "</td>\n";
                echo "   <td>" . text($phone) . "</td>\n";
                echo "   <td>" . text($row['ss']) . "</td>\n";
                echo "   <td>" . text($row['street'] . ' ' . $row['postal_code']) . "</td>\n";
                echo "  </tr>\n";
            }
            ?>
        </table>
    </div>
    <?php
}
?>

<p>
    <input type='button' value='<?php echo xla('Add New Patient'); ?>' onclick="openPatient(0)"/>
    <input type='button' value='<?php echo xla('Cancel'); ?>' onclick="window.close()"/>
</p>

</form>
</center>
</body>
</html>
