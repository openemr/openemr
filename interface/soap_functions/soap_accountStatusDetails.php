<?php

/**
 * interface/soap_functions/soap_accountStatusDetails.php Display current
 * patients Ensora eRx account status.
 *
 * @package    OpenEMR
 * @subpackage Ensora
 * @link       https://www.open-emr.org
 * @author     Eldho Chacko <eldho@zhservices.com>
 * @author     Vinish K <vinish@zhservices.com>
 * @author     Sam Likins <sam.likins@wsi-services.com>
 * @copyright  Copyright (c) 2011 ZMG LLC <sam@zhservices.com>
 * @license    https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . '/../globals.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxGlobals.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxStore.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/xmltoarray_parser_htmlfix.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxSOAP.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRx_xml.php');

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

set_time_limit(0);
$GLOBALS_REF = $GLOBALS;
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$eRxSOAP = new eRxSOAP();
$eRxSOAP->setGlobals(new eRxGlobals($GLOBALS_REF))
    ->setStore(new eRxStore())
    ->setAuthUserId($session->get('authUserID'));

if (array_key_exists('patient', $_REQUEST)) {
    $eRxSOAP->setPatientId($_REQUEST['patient']);
} elseif (OEGlobalsBag::getInstance()->has('pid')) {
    $eRxSOAP->setPatientId(OEGlobalsBag::getInstance()->get('pid'));
}

$accountStatus = $eRxSOAP->getAccountStatus()
    ->GetAccountStatusResult->accountStatusDetail;

?>
<head>
    <?php Header::setupHeader(); ?>
</head>
<body class='body_top'>
    <table class='text' align=center width='90%' height='80%' style='padding-top:6%'>
        <tr>
            <th colspan=2><?php echo xlt('eRx Account Status'); ?></th>
        </tr>
        <tr>
            <td><?php echo xlt('Pending Rx Count'); ?></td>
            <td><?php echo $accountStatus->PendingRxCount;?></td>
        </tr>
        <tr>
            <td><?php echo xlt('Alert Count'); ?></td>
            <td><?php echo $accountStatus->AlertCount;?></td>
        </tr>
        <tr>
            <td><?php echo xlt('Fax Count'); ?></td>
            <td><?php echo $accountStatus->FaxCount;?></td>
        </tr>
        <tr>
            <td><?php echo xlt('Pharm Com Count'); ?></td>
            <td><?php echo $accountStatus->PharmComCount;?></td>
        </tr>
    </table>
</body>
