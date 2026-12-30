<?php

/**
 * Installs the PatientFilter module ACLs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yuriy Gershem <yuriyge@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** @var bool $aclSetupFlag */
// Ensure this script is not called separately
if ($aclSetupFlag !== true) {
    die(function_exists('xlt') ? xlt('Authentication Error') : 'Authentication Error');
}

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\OEGlobalsBag;

AclExtended::addObjectSectionAcl('pfeh', 'PatientFilter');

AclExtended::addObjectAcl('pfeh', 'Fields Filter', 'field_filter', 'Fields Filter');
AclExtended::addObjectAcl('pfeh', 'Hook Filter', 'hooks', 'Hook Filter');
AclExtended::addObjectAcl('pfeh', 'Parameters', 'params', 'Parameters');

$physicians_write = AclExtended::getAclIdNumber('Physicians', 'write');
AclExtended::updateAcl($physicians_write, 'Physicians', 'pfeh', 'Fields Filter', 'field_filter', 'Fields Filter', 'write');
AclExtended::updateAcl($physicians_write, 'Physicians', 'pfeh', 'Hook Filter', 'hooks', 'Hook Filter', 'write');
AclExtended::updateAcl($physicians_write, 'Physicians', 'pfeh', 'Parameters', 'params', 'Parameters', 'write');

?>
<html>
<head>
    <title>PatientFilter ACL Setup</title>
    <link rel=STYLESHEET href="<?php echo attr('interface/themes/style_blue.css?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>">
</head>
<body>
<b>OpenEMR[PatientFilter] ACL Setup</b>
<br>
All done configuring and installing access controls (php-GACL)!
</body>
</html>
