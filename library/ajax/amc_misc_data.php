<?php

/**
 * This file contains functions to manage some AMC items.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2011-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// The AMC items are recorded from the medical record pages (patients/med) and
// from the encounter form checkboxes (encounters/notes).
if (
    !AclMain::aclCheckCore('patients', 'med', '', ['write', 'addonly'])
    && !AclMain::aclCheckCore('encounters', 'notes', '', ['write', 'addonly'])
) {
    AccessDeniedHelper::deny('amc_misc_data.php: patients/med or encounters/notes write required', format: AccessDeniedResponseFormat::Json);
}

$request = CurrentRequest::get()->request;
$amcId = $request->getString('amc_id');
$complete = $request->getString('complete');
$mode = $request->getString('mode');
$patientId = $request->getString('patient_id');

//  If all items are valid(ie. not empty) (note object_category and object_id and date_created can be empty), then proceed.
if ($amcId !== '' && $complete !== '' && $mode !== '' && $patientId !== '') {
    processAmcCall(
        $amcId,
        $complete,
        $mode,
        $patientId,
        $request->getString('object_category'),
        $request->getString('object_id'),
        $request->getString('date_created'),
    );
}
