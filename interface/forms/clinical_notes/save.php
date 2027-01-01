<?php

/**
 * Clinical Notes form save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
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
use OpenEMR\Services\ClinicalNotesService;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}

$form_id = EncounterFormAccess::requireSaveAccess(CurrentRequest::get()->query, 'id', 'clinical_notes');
// The notes below take the open encounter, so the form they belong to must be in it.
EncounterFormAccess::assertFormBelongsToSessionPatient($form_id, 'clinical_notes', sessionEncounter: $encounter);

// TODO: This should all be rolled into a transaction

$code = $_POST["code"];
$code_text = $_POST["codetext"];
$code_date = $_POST["code_date"];
$code_des = $_POST["description"];
$ids = $_POST['id'] ?? [];
$count = $_POST["count"];
$clinical_notes_type = $_POST['clinical_notes_type'];
$clinical_notes_category = $_POST['clinical_notes_category'];
$linked_documents = $_POST['linked_documents'] ?? [];
$linked_results = $_POST['linked_results'] ?? [];
$note_relations = "";

$clinicalNotesService = new ClinicalNotesService();

if (!empty($form_id)) {
    $pid = $session->get('pid');
    $encounter = $session->get('encounter');
    $existingIds  = $clinicalNotesService->getClinicalNoteIdsForPatientForm($form_id, $pid, $encounter);

    // in order to find the ids that are unique we have to operate on the same type system, we'll convert everything into
    // an integer
    // the database BIGINT(20).  Its very, very unlikely we will run into overflow problems here.
    $existingIdInts = array_map(intval(...), $existingIds);
    $submittedIdInts = array_map(intval(...), array_filter($ids, is_numeric(...)));

    // now grab all of the ids that exist that were not submitted so we can mark them as inactive.  This does a
    // mathematical set subtraction.  We don't really delete the records as we need an audit trail here.
    $recordsIdsToDelete = array_diff($existingIdInts, $submittedIdInts);
    foreach ($recordsIdsToDelete as $recordId) {
        $clinicalNotesService->setActivityForClinicalRecord(
            $recordId,
            $pid,
            $encounter,
            ClinicalNotesService::ACTIVITY_INACTIVE
        );
    }
} else {
    $form_id = $clinicalNotesService->createClinicalNotesParentForm($session->get('pid'), $session->get('encounter'), $userauthorized);
}

// create our records let the underlying service fix everything
$note_records = [];

$count = array_filter($count);
if (!empty($count)) {
    $authUser = $session->get('authUser');
    $pid = $session->get('pid');
    $encounter = $session->get('encounter');
    $authProvider = $session->get('authProvider');
    foreach ($count as $key => $codeval) {
        $record = [];
        $record['id'] = $ids[$key] ?? null; // new records we don't set an id
        $record['form_id'] = $form_id;
        $record['code'] = $code[$key] ?: '';
        $record['codetext'] = $code_text[$key] ?: null;
        $record['description'] = $code_des[$key] ?: null;
        $record['clinical_notes_type'] = $clinical_notes_type[$key] ?: null;
        $record['clinical_notes_category'] = $clinical_notes_category[$key] ?: null;
        if (empty($record['id'])) {
            // we only populate this on an insert as we don't want someone tampering with the user that created this
            // record, this avoids issues where the record can be impersonated by someone else (IE falsifying who entered
            // the note).
            $record['user'] = $authUser;
        }
        // this is for related issues to the note
        $record['note_related_to'] = parse_note($record['description']);
        // note this is the form_id from the forms table and is NOT a unique record id

        $record['pid'] = $pid;
        $record['encounter'] = $encounter;
        $record['authorized'] = $userauthorized;
        $record['date'] = DateToYYYYMMDD($code_date[$key]);
        $record['groupname'] = $authProvider;
        $record['activity'] = ClinicalNotesService::ACTIVITY_ACTIVE;

        // Save the clinical note record
        $savedRecord = $clinicalNotesService->saveArray($record);
        $clinicalNoteId = $savedRecord['id'];

        // AI Generated
        // Handle linked documents
        if (isset($linked_documents[$key]) && !empty($linked_documents[$key])) {
            $documentsData = json_decode((string) $linked_documents[$key], true);
            if (is_array($documentsData)) {
                $clinicalNotesService->saveLinkedDocuments($clinicalNoteId, $documentsData, $authUser);
            }
        } else {
            // Clear existing linked documents if none provided
            $clinicalNotesService->clearLinkedDocuments($clinicalNoteId);
        }

        // Handle linked results
        if (isset($linked_results[$key]) && !empty($linked_results[$key])) {
            $resultsData = json_decode((string) $linked_results[$key], true);
            if (is_array($resultsData)) {
                $clinicalNotesService->saveLinkedResults($clinicalNoteId, $resultsData, $authUser);
            }
        } else {
            // Clear existing linked results if none provided
            $clinicalNotesService->clearLinkedResults($clinicalNoteId);
        }
        // End AI Generated
    }
}

formHeader("Redirecting....");
formJump();
formFooter();
