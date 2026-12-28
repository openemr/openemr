<?php

/**
 * @package   OpenEMR Modules setup_facilities
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule\Services;

require_once(dirname(__DIR__, 4) . "/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;

// Facility mapping is a site-wide administrator function: menu `acl_req` =
// ["admin", "super"], parent setup page requires admin/super. The subpage
// is also reachable directly, so it must apply the same admin/super gate
// rather than the narrower `patients/rx` scope.
if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/super: Weno Facility Setup", xl("Weno Facility Setup"));
}

$wenoLog = new WenoLogService();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if ($_POST !== []) {
    CsrfUtils::checkCsrfInput(INPUT_POST, key: 'csrf_token', dieOnFail: true);
    unset($_POST['csrf_token']);
    foreach ($_POST as $location) {
        sqlQuery("update facility set weno_id = ? where id = ?", [$location[1], $location[0]]);
    }

    $posted = json_encode($_POST);
    $wenoLog->insertWenoLog("Module setup modified.", "Facility Locations save.", $posted);
}

$list = sqlStatement("SELECT id, name, street, city, weno_id FROM facility");
$facilities = [];
while ($row = sqlFetchArray($list)) {
    $facilities[] = $row;
}

?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Facility IDs'); ?></title>
    <?php Header::setupHeader(); ?>
</head>
<script>
    $(function () {
        const persistChange = document.querySelectorAll('.persist');
        const successMsg = <?php echo xlj('Auto Saved!'); ?>;
        let isPersistEvent = false;

        persistChange.forEach(persist => {
            persist.addEventListener('change', () => {
                top.restoreSession();
                asyncAlertMsg(successMsg, 1000, 'success')
                .then(() => {
                    isPersistEvent = true;
                    $("#save_weno_id").click();
                });
            });
        });
    });
</script>
<body class="body_top">
    <div>
        <div class="container-fluid" id="facility">
            <h6 class="text-center"><small><cite><?php echo xlt("Auto Save On for Facility Weno Location."); ?></cite></small></h6>
            <form name="wenofacilityinfo" method="post" action="setup_facilities.php" onsubmit="return top.restoreSession()">
                <input type="hidden" name="csrf_token" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>">
                <table class="table table-sm table-hover table-striped table-borderless">
                    <thead>
                    <tr>
                        <th></th>
                        <th><?php print xlt('Facility Name'); ?></th>
                        <th><?php print xlt('Address'); ?></th>
                        <th><?php print xlt('City'); ?></th>
                        <th><?php print xlt('Weno Location ID'); ?></th>
                    </tr>
                    </thead>
                    <?php
                    $i = 0;
                    foreach ($facilities as $facility) {
                        print "<tr>";
                        print "<td><input type='hidden' name='location" . $i . "[]' value='" . attr($facility['id']) . "'></td>";
                        print "<td>" . text($facility["name"]) . "</td><td>" . text($facility['street'])
                            . "</td><td>" . text($facility['city']) . "</td><td><input type='text' class='persist' id='weno_id' name='location" . $i
                            . "[]' value='" . text($facility['weno_id']) . "'></td>";
                        print "</tr>";
                        ++$i;
                    }
                    ?>
                </table>
                <button type="submit" value="update" id="save_weno_id" class="btn btn-primary float-right d-none"><?php echo xla('Update'); ?></button>
            </form>
        </div>
    </div>
</body>
</html>
