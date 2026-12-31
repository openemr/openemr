<?php

/**
 * aftercare_plan save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Naina Mohamed <naina@capminds.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2012-2013 Naina Mohamed <naina@capminds.com> CapMinds Technologies
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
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

if (! $encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

$id = EncounterFormAccess::requireRequestId(CurrentRequest::get()->query, 'id', 'aftercare_plan');
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'aftercare_plan');

$sets = "pid = ?,
    groupname = ?,
    user = ?,
    authorized = ?,
    activity = 1,
    date = NOW(),
    provider = ?,
    client_name = ?,
    admit_date = ?,
    discharged = ?,
    goal_a_acute_intoxication =  ?,
    goal_a_acute_intoxication_I = ?,
    goal_a_acute_intoxication_II = ?,
    goal_b_emotional_behavioral_conditions = ?,
    goal_b_emotional_behavioral_conditions_I = ?,
    goal_c_relapse_potential = ?,
    goal_c_relapse_potential_I =  ?";


if (empty($id)) {
    $newid = sqlInsert(
        "INSERT INTO form_aftercare_plan SET $sets",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider"),
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "admit_date"),
            InputString::of(CurrentRequest::get()->request, "discharged"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication_I"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication_II"),
            InputString::of(CurrentRequest::get()->request, "goal_b_emotional_behavioral_conditions"),
            InputString::of(CurrentRequest::get()->request, "goal_b_emotional_behavioral_conditions_I"),
            InputString::of(CurrentRequest::get()->request, "goal_c_relapse_potential"),
            InputString::of(CurrentRequest::get()->request, "goal_c_relapse_potential_I")
        ]
    );

    (new FormService())->addForm($encounter, "Aftercare Plan", $newid, "aftercare_plan", $pid, $userauthorized);
} else {
    sqlStatement(
        "UPDATE form_aftercare_plan SET $sets WHERE id = ?;",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider"),
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "admit_date"),
            InputString::of(CurrentRequest::get()->request, "discharged"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication_I"),
            InputString::of(CurrentRequest::get()->request, "goal_a_acute_intoxication_II"),
            InputString::of(CurrentRequest::get()->request, "goal_b_emotional_behavioral_conditions"),
            InputString::of(CurrentRequest::get()->request, "goal_b_emotional_behavioral_conditions_I"),
            InputString::of(CurrentRequest::get()->request, "goal_c_relapse_potential"),
            InputString::of(CurrentRequest::get()->request, "goal_c_relapse_potential_I"),
            $id
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
