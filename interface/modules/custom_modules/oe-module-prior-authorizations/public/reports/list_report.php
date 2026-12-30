<?php

/**
 * Prior Authorization Manager: report of patients with prior authorizations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2022 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__FILE__, 6) . "/globals.php";

use Juggernaut\OpenEMR\Modules\PriorAuthModule\Controller\AuthorizationService;
use OpenEMR\BC\Utilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

if (!AclMain::aclCheckCore('patients', 'docs')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/docs: Prior Auths Report", xl("Prior Auths Report"));
}

$data = new AuthorizationService();
$patients = $data->listPatientAuths();

?>
<!doctype html>
<html lang="en">
<head>
    <?php Header::setupHeader(['common', 'opener']) ?>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, user-scalable=no, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title><?php echo xlt("List Existing Prior Auths Report"); ?></title>
    <script>
        // opens the demographic and encounter screens in a new window
        function openNewTopWindow(newpid) {
            top.restoreSession();
            const params = new URLSearchParams({set_pid: newpid, csrf_token_form: top.csrf_token_js});
            top.RTop.location = <?php echo js_escape(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/patient_file/summary/demographics.php?'); ?> + params;
        }
    </script>
</head>
<body>
    <div class="container-lg" style="padding-top: 6em">
        <h1><?php echo xlt("Prior Auths") ?></h1>
        <div class="table">
            <table class="table table-striped">
                <caption><?php echo xlt("Patients with prior auths"); ?></caption>
                <th scope="col"><?php echo xlt("MRN"); ?></th>
                <th scope="col"><?php echo xlt("Name"); ?></th>
                <th scope="col"><?php echo xlt("Ins"); ?></th>
                <th scope="col"><?php echo xlt("Auths"); ?></th>
                <th scope="col"><?php echo xlt("Start"); ?></th>
                <th scope="col"><?php echo xlt("End"); ?></th>
                <th scope="col">#<?php echo xlt("of Units"); ?></th>
                <th scope="col"><?php echo xlt("Remaining"); ?></th>

                <?php
                $count = 0;
                $name = '';
                while ($iter = sqlFetchArray($patients)) {
                    $pid = !empty($iter['pid']) ? $iter['pid'] : $iter['mrn'];

            // This part requires custom form and custom table to function
            /*
                    $requireAuth = AuthorizationService::requiresAuthorization($iter['pid']);
                    $status = AuthorizationService::patientInactive($pid);

                    if ($iter['provider'] != 133 && ($requireAuth['field_value'] != 'YES')) {
                        continue;
                    }

                    if ($status['status'] == 'inactive') {
                        continue;
                    }
            */

                    $numbers = AuthorizationService::countUsageOfAuthNumber(
                        $iter['auth_num'],
                        $pid,
                        $iter['cpt'],
                        $iter['start_date'],
                        $iter['end_date']
                    );
                    $insurance = AuthorizationService::insuranceName($pid);

                    if ($name !== $iter['fname'] . " " . $iter['lname']) {
                        print "<tr><td><a href='#' onclick='openNewTopWindow(" . attr_js($pid) . ")'>" . text($pid) . "</a></td>";
                        print "<td><strong>" . text($iter['lname']) . ", " . text($iter['fname']) . "</strong></td>";
                        print "<td style='max-width:75px;'>" . text($insurance) . "</td>";
                    } else {
                        print "<td></td>";
                        print "<td></td>";
                        print "<td></td>";
                    }
                    print "<td>" . text($iter['auth_num']) . "</td>";
                    print "<td>" . text($iter['start_date']) . "</td>";
                    print "<td>" . text($iter['end_date']) . "</td>";
                    if (($iter['end_date'] < date('Y-m-d')) && !Utilities::isDateEmpty($iter['end_date']) && !empty($iter['auth_num'])) {
                        print "<td style='color: red'><strong>" . xlt('Expired') . "</strong></td>";
                        print "<td></td>";
                    } else {
                        print "<td>" . text($iter['init_units']) . "</td>";
                        $unitCount = $iter['init_units'] - $numbers;
                        if ($unitCount > 0) {
                            print "<td>" . text($unitCount) . "</td>";
                        } else {
                            print "<td>&nbsp</td>";
                        }
                    }

                    print "</tr>";
                    $name = $iter['fname'] . " " . $iter['lname'];
                    $count++;
                }
                ?>
            </table>
            <table>
                <tr>Count <?php echo $count; ?></tr>
            </table>

        </div>
        &copy; <?php echo date('Y') . " Juggernaut Systems Express" ?>
    </div>

</body>
</html>
