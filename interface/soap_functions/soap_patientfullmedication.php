<?php

/**
 * interface/soap_functions/soap_patientfullmedication.php Check current
 * patients Medications TTL status and perform a SOAP call to Ensora if
 * elapsed.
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

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

require_once(__DIR__ . '/../globals.php');
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxGlobals.php');
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxStore.php');
require_once(OEGlobalsBag::getInstance()->getSrcDir() . '/xmltoarray_parser_htmlfix.php');
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRxSOAP.php');
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/eRx_xml.php');

set_time_limit(0);

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$eRxSOAP = new eRxSOAP();
$GLOBALS_REF = $GLOBALS;
$eRxSOAP->setGlobals(new eRxGlobals($GLOBALS_REF))
    ->setStore(new eRxStore())
    ->setAuthUserId($session->get('authUserID'));

if (array_key_exists('patient', $_REQUEST)) {
    $eRxSOAP->setPatientId($_REQUEST['patient']);
} elseif (OEGlobalsBag::getInstance()->has('pid')) {
    $eRxSOAP->setPatientId(OEGlobalsBag::getInstance()->get('pid'));
}

if (
    (array_key_exists('refresh', $_REQUEST)
        && $_REQUEST['refresh'] == 'true')
    || $eRxSOAP->elapsedTTL(eRxSOAP::ACTION_MEDICATIONS)
    || $eRxSOAP->checkPatientImportStatus(eRxSOAP::FLAG_PRESCRIPTION_PRESS)
) {
    $insertedRows = $eRxSOAP->insertUpdateMedications();

    $message = $insertedRows
        ? xl('Prescription History import successfully completed')
        : xl('Nothing to import for Prescription');

    $eRxSOAP->updatePatientImportStatus(eRxSOAP::FLAG_PRESCRIPTION_IMPORT)
        ->updateTTL(eRxSOAP::ACTION_MEDICATIONS);
} else {
    $message = xl('Import deferred for time-to-live');
}

echo text($message);
