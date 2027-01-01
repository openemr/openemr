<?php

/**
 * Gad-7 save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ruth Moulton <moulton ruth@muswell.me.uk>
 * @copyright Copyright (c) 2021 ruth moulton <ruth@muswell.me.uk>
 *
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$formIdInput = InputInt::of(CurrentRequest::get()->query, 'id');
$formId = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;

EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'gad7');

if (!$encounter) {
    $encounter = date("Ymd");
}

if (InputString::of(CurrentRequest::get()->query, "mode") == "new") {
    $newid = formSubmit("form_gad7", $_POST, $formId, $userauthorized);
    (new FormService())->addForm($encounter, "GAD-7 Form", $newid, "gad7", $pid, $userauthorized);
} elseif (InputString::of(CurrentRequest::get()->query, "mode") == "update") {
    EncounterFormAccess::requirePositiveFormId($formId, 'gad7');
    $pid = $session->get('pid');
    $authProvider = $session->get('authProvider');
    $authUser = $session->get('authUser');
    sqlStatement(
        "update form_gad7 set pid = ?,
            groupname = ?,
            user = ?,
            authorized = ?,
            activity = 1,
            nervous_score=?,
            control_worry_score=?,
            worry_score=?,
            relax_score=?,
            restless_score=?,
            irritable_score=?,
            fear_score=?,
            difficulty=?
            where id=? ",
        [
            $pid,
            $authProvider,
            $authUser,
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "nervous_score"),
            InputString::of(CurrentRequest::get()->request, "control_worry_score"),
            InputString::of(CurrentRequest::get()->request, "worry_score"),
            InputString::of(CurrentRequest::get()->request, "relax_score"),
            InputString::of(CurrentRequest::get()->request, "restless_score"),
            InputString::of(CurrentRequest::get()->request, "irritable_score"),
            InputString::of(CurrentRequest::get()->request, "fear_score"),
            InputString::of(CurrentRequest::get()->request, "difficulty"),
            $formId
        ]
    );
}

SessionUtil::setSession('encounter', $encounter);
formHeader("Redirecting....");
formJump();
formFooter();
