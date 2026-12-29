<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @copyright Copyright (c) 2011 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Session\SessionWrapperFactory;

require_once("../../interface/globals.php");

// TODO: @adunsulag should this be locked down to a specific ACL?

$action         = $_POST['action'];
$updateRecordsArray     = $_POST['clorder'];

if ($action === 'updateRecordsListings') {
    $listingCounter = 1;
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $authUserID = $session->get('authUserID');
    foreach ($updateRecordsArray as $recordIDValue) {
        $query = "UPDATE template_users SET tu_template_order = ? WHERE tu_template_id = ? AND tu_user_id=?";
        sqlStatement($query, [$listingCounter,$recordIDValue,$authUserID]);
        $listingCounter += 1;
    }
}
