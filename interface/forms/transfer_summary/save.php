<?php

/**
 * transfer summary form.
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

if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

$id = EncounterFormAccess::requireRequestId(CurrentRequest::get()->query, 'id', 'transfer_summary');
EncounterFormAccess::assertFormBelongsToSessionPatient($id, 'transfer_summary');

$sets = "pid = ?,
  groupname = ?,
  user = ?,
  authorized = ?,
  activity = 1,
  date = NOW(),
  provider = ?,
  client_name = ?,
  transfer_to = ?,
  transfer_date = ?,
  status_of_admission = ?,
  diagnosis = ?,
  intervention_provided = ?,
  overall_status_of_discharge = ?";


if (empty($id)) {
    $newid = sqlInsert(
        "INSERT INTO form_transfer_summary SET $sets",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider") ?? '',
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "transfer_to"),
            InputString::of(CurrentRequest::get()->request, "transfer_date"),
            InputString::of(CurrentRequest::get()->request, "status_of_admission"),
            InputString::of(CurrentRequest::get()->request, "diagnosis"),
            InputString::of(CurrentRequest::get()->request, "intervention_provided"),
            InputString::of(CurrentRequest::get()->request, "overall_status_of_discharge")
        ]
    );
    (new FormService())->addForm($encounter, "Transfer Summary", $newid, "transfer_summary", $pid, $userauthorized);
} else {
    sqlStatement(
        "UPDATE form_transfer_summary SET $sets WHERE id = ?",
        [
            $session->get('pid'),
            $session->get('authProvider'),
            $session->get('authUser'),
            $userauthorized,
            InputString::of(CurrentRequest::get()->request, "provider") ?? '',
            InputString::of(CurrentRequest::get()->request, "client_name"),
            InputString::of(CurrentRequest::get()->request, "transfer_to"),
            InputString::of(CurrentRequest::get()->request, "transfer_date"),
            InputString::of(CurrentRequest::get()->request, "status_of_admission"),
            InputString::of(CurrentRequest::get()->request, "diagnosis"),
            InputString::of(CurrentRequest::get()->request, "intervention_provided"),
            InputString::of(CurrentRequest::get()->request, "overall_status_of_discharge"),
            $id
        ]
    );
}

formHeader("Redirecting....");
formJump();
formFooter();
