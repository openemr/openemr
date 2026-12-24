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

if ($_GET["mode"] == "new") {
    $newid = formSubmit("form_gad7", $_POST, $formId, $userauthorized);
    (new FormService())->addForm($encounter, "GAD-7 Form", $newid, "gad7", $pid, $userauthorized);
} elseif ($_GET["mode"] == "update") {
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
            $_POST["nervous_score"],
            $_POST["control_worry_score"],
            $_POST["worry_score"],
            $_POST["relax_score"],
            $_POST["restless_score"],
            $_POST["irritable_score"],
            $_POST["fear_score"],
            $_POST["difficulty"],
            $formId
        ]
    );
}

SessionUtil::setSession('encounter', $encounter);
formHeader("Redirecting....");
formJump();
formFooter();
