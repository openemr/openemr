<?php

/**
 * ACL upgrades for the PatientFilter module
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** @var bool $aclSetupFlag */
// Ensure this script is not called separately
if ($aclSetupFlag !== true) {
    die(function_exists('xlt') ? xlt('Authentication Error') : 'Authentication Error');
}

use OpenEMR\Common\Acl\AclExtended;

return $ACL_UPGRADE = [

    '0.2.0' => function (): void {
        $physicians_write = AclExtended::getAclIdNumber('Physicians', 'write');
        $accounting_view = AclExtended::getAclIdNumber('Accounting', 'view');
        AclExtended::addObjectAcl('pfeh', 'Information', 'info_m', 'Information');

        AclExtended::updateAcl($physicians_write, 'Physicians', 'pfeh', 'Information', 'info_m', 'Information', 'write');

        AclExtended::updateAcl($accounting_view, 'Accounting', 'pfeh', 'Information', 'info_m', 'Information', 'write');
        AclExtended::updateAcl($accounting_view, 'Accounting', 'pfeh', 'Fields Filter', 'field_filter', 'Fields Filter', 'write');
        AclExtended::updateAcl($accounting_view, 'Accounting', 'pfeh', 'Hook Filter', 'hooks', 'Hook Filter', 'write');
        AclExtended::updateAcl($accounting_view, 'Accounting', 'pfeh', 'Parameters', 'params', 'Parameters', 'write');
    },
    '0.2.1' => function (): void {
        $physicians_write = AclExtended::getAclIdNumber('Physicians', 'write');
        $accounting_view = AclExtended::getAclIdNumber('Accounting', 'view');

        AclExtended::addObjectAcl('pfeh', 'Cards', 'cards', 'Cards');
        AclExtended::updateAcl($physicians_write, 'Physicians', 'pfeh', 'Cards', 'cards', 'Cards', 'write');
        AclExtended::updateAcl($accounting_view, 'Accounting', 'pfeh', 'Cards', 'cards', 'Cards', 'write');
    },
];
