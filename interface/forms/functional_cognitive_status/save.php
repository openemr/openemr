<?php

/**
 * Functional cognitive status form save.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\EncounterFormIds;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

$id = EncounterFormAccess::requireSaveAccess(CurrentRequest::get()->query, 'id', 'functional_cognitive_status');
// The rows below take the open encounter, so the form they belong to must be in it.
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'functional_cognitive_status', sessionEncounter: $encounter);
$code = $_POST["code"];
$code_text = $_POST["codetext"];
$code_date = $_POST["code_date"];
$code_des = $_POST["description"];
$code_activity = $_POST["activity1"];

if ($id && $id != 0) {
    sqlStatement("DELETE FROM `form_functional_cognitive_status` WHERE id=? AND pid = ? AND encounter = ?", [$id, $session->get('pid'), $session->get('encounter')]);
    $newid = $id;
} else {
    $newid = EncounterFormIds::FunctionalCognitiveStatus->next();

    (new FormService())->addForm($encounter, "Functional and Cognitive Status Form", $newid, "functional_cognitive_status", $session->get('pid'), $userauthorized);
}

$code_text = array_filter($code_text);

if (!empty($code_text)) {
    $pid = $session->get('pid');
    $authProvider = $session->get('authProvider');
    $authUser = $session->get('authUser');
    $encounter = $session->get('encounter');
    foreach ($code_text as $key => $codeval) :
        $sets = "id = ?,
            pid = ?,
            groupname = ?,
            user = ?,
            encounter = ?,
            authorized = ?,
            activity = ?,
            code = ?,
            codetext = ?,
            description= ?,
            date = ?";
        sqlStatement(
            "INSERT INTO form_functional_cognitive_status SET $sets",
            [
                $newid,
                $pid,
                $authProvider,
                $authUser,
                $encounter,
                $userauthorized,
                $code_activity[$key],
                $code[$key],
                $code_text[$key],
                $code_des[$key],
                $code_date[$key]
            ]
        );
    endforeach;
}

formHeader("Redirecting....");
formJump();
formFooter();
