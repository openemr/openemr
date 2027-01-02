<?php

/**
 * Functions to globally validate and prepare data for sql database insertion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2010-2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2011 Rod Roark <rod@sunsetsystems.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\OEGlobalsBag;

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// The dashboard needs patients/demo, and lists only active repeating LBF layouts.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::deny('ACL check failed for patients/demo: LBF fragment');
}

$lbf_form_id = CurrentRequest::get()->query->getString('formname');
$layout = QueryUtils::querySingleRow(
    "SELECT grp_aco_spec FROM layout_group_properties
        WHERE grp_form_id = ?
            AND grp_form_id LIKE 'LBF%'
            AND grp_group_id = ''
            AND grp_repeats > 0
            AND grp_activity = 1",
    [$lbf_form_id]
);
if (!is_array($layout)) {
    AccessDeniedHelper::deny('LBF fragment requested for a layout the dashboard does not list');
}
// The layout's own permission, as the dashboard applies it to the card.
$layoutAcoSpec = $layout['grp_aco_spec'] ?? '';
if (is_string($layoutAcoSpec) && $layoutAcoSpec !== '' && !AclMain::aclCheckAcoSpec($layoutAcoSpec)) {
    AccessDeniedHelper::deny('ACL check failed for the layout permission: LBF fragment');
}
?>
<div id='<?php echo attr($lbf_form_id); ?>' style='margin-top: 3px; margin-left: 10px; margin-right: 10px'>
    <br />
    <?php
    // Retrieve most recent instance of this form for this patient.
    $result = sqlQuery(
        "SELECT f.form_id, f.form_name, fe.date " .
        "FROM forms AS f, form_encounter AS fe WHERE " .
        "f.pid = ? AND f.formdir = ? AND " .
        "f.deleted = 0 AND " .
        "fe.pid = f.pid AND fe.encounter = f.encounter " .
        "ORDER BY fe.date DESC, f.encounter DESC, f.date DESC " .
        "LIMIT 1",
        [$pid, $lbf_form_id]
    );

    if (!$result) { // If there are none
        ?>
        <span class='text'> <?php echo xlt("None have been documented"); ?>
  </span>
    <?php } else { ?>
        <span class='text'><b>
        <?php
        echo text(xl('Most recent from') . ": " .
        oeFormatShortDate(substr((string) $result['date'], 0, 10)));
        ?>
  </b></span>
        <br />
        <br />
        <?php
        include_once(OEGlobalsBag::getInstance()->getKernel()->getIncludeRoot() . "/forms/LBF/report.php");
        lbf_report('', '', 2, $result['form_id'], $lbf_form_id);
        ?>
        <span class='text'>
  <br />
  <a href='<?php echo attr('../encounter/trend_form.php?' . QueryString::buildUntyped(['formname' => $lbf_form_id])); ?>' onclick='top.restoreSession()'>
        <?php echo xlt('Click here to view and graph'); ?>
  </a>
  </span>
    <?php } ?>
    <br />
    <br />
</div>
