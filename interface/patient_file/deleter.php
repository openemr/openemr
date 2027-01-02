<?php

/**
 * delete tool, for logging and removing patient data.
 *
 * Called from many different pages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2005-2020 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('../globals.php');

use OpenEMR\BC\Utilities;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PatientFile\Deletion\DeletionKind;
use OpenEMR\PatientFile\Deletion\DeletionRequest;
use OpenEMR\Services\ReferralTaskService;
use OpenEMR\Services\UserService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

if (!empty($_GET)) {
    CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);
}

// One record. A document request that also names the patient is refused here,
// before the confirmation and before either deletion branch can run.
$deletion = DeletionRequest::parse(CurrentRequest::get()->query);
if (!$deletion instanceof DeletionRequest) {
    AccessDeniedHelper::deny('Delete request did not name exactly one record');
}

$patient = $deletion->kind === DeletionKind::Patient ? (int) $deletion->id : 0;
$encounterid = $deletion->kind === DeletionKind::Encounter ? (int) $deletion->id : 0;
$formid = $deletion->kind === DeletionKind::Form ? (int) $deletion->id : 0;
$issue = $deletion->kind === DeletionKind::Issue ? $deletion->id : '';
$document = $deletion->kind === DeletionKind::Document ? (int) $deletion->id : 0;
$documentPid = $deletion->documentPid;
$payment = $deletion->kind === DeletionKind::Payment ? $deletion->id : '';
$billing = $deletion->kind === DeletionKind::Billing ? $deletion->id : '';
$transaction = $deletion->kind === DeletionKind::Transaction ? (int) $deletion->id : 0;

$info_msg = "";

/**
 * Delete rows, with logging, for the specified table using the
 * specified WHERE clause.
 *
 * @param list<scalar> $binds
 */
function deleter_row_delete(string $table, string $where, array $binds = []): void
{
    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    $tres = QueryUtils::sqlStatementThrowException("SELECT * FROM " . escape_table_name($table) . " WHERE $where", $binds);
    $count = 0;
    while ($trow = QueryUtils::fetchArrayFromResultSet($tres)) {
        $logstring = "";
        foreach ($trow as $key => $value) {
            if (Utilities::isDateEmpty($value)) {
                continue;
            }

            if ($logstring) {
                $logstring .= " ";
            }

            $logstring .= $key . "= '" . $value . "' ";
        }

        EventAuditLogger::getInstance()->newEvent("delete", $session->get('authUser'), $session->get('authProvider'), 1, "$table: $logstring");
        ++$count;
    }

    if ($count) {
        $query = "DELETE FROM " . escape_table_name($table) . " WHERE $where";
        if (!OEGlobalsBag::getInstance()->getBoolean('sql_string_no_show_screen')) {
            echo text($query) . "<br />\n";
        }

        QueryUtils::sqlStatementThrowException($query, $binds);
    }
}

/**
 * Deactivate rows, with logging, for the specified table using the
 * specified SET and WHERE clauses.
 *
 * @param list<scalar> $binds
 */
function deleter_row_modify(string $table, string $set, string $where, array $binds = []): void
{
    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    if (QueryUtils::querySingleRow("SELECT * FROM " . escape_table_name($table) . " WHERE $where", $binds)) {
        EventAuditLogger::getInstance()->newEvent("deactivate", $session->get('authUser'), $session->get('authProvider'), 1, "$table: $where");
        $query = "UPDATE " . escape_table_name($table) . " SET $set WHERE $where";
        if (!OEGlobalsBag::getInstance()->getBoolean('sql_string_no_show_screen')) {
            echo text($query) . "<br />\n";
        }

        QueryUtils::sqlStatementThrowException($query, $binds);
    }
}

// Delete and undo product sales for a given patient or visit.
// This is special because it has to replace the inventory.
//
function delete_drug_sales($patient_id, $encounter_id = 0): void
{
    if ($encounter_id) {
        QueryUtils::sqlStatementThrowException(
            "UPDATE drug_sales AS ds, drug_inventory AS di " .
            "SET di.on_hand = di.on_hand + ds.quantity " .
            "WHERE ds.encounter = ? AND di.inventory_id = ds.inventory_id",
            [$encounter_id]
        );
        deleter_row_delete("drug_sales", "encounter = ?", [$encounter_id]);
    } else {
        QueryUtils::sqlStatementThrowException(
            "UPDATE drug_sales AS ds, drug_inventory AS di " .
            "SET di.on_hand = di.on_hand + ds.quantity " .
            "WHERE ds.pid = ? AND ds.encounter != 0 AND di.inventory_id = ds.inventory_id",
            [$patient_id]
        );
        deleter_row_delete("drug_sales", "pid = ?", [$patient_id]);
    }
}

// Delete a form's data that is specific to that form.
//
function form_delete($formdir, $formid, $patient_id, $encounter_id): void
{
    $formdir = ($formdir == 'newpatient') ? 'encounter' : $formdir;
    $formdir = ($formdir == 'newGroupEncounter') ? 'groups_encounter' : $formdir;
    if (str_starts_with((string) $formdir, 'LBF')) {
        deleter_row_delete("lbf_data", "form_id = ?", [$formid]);
        // Delete the visit's "source=visit" attributes that are not used by any other form.
        $where = "pid = ? AND encounter = ? AND field_id NOT IN (" .
          "SELECT lo.field_id FROM forms AS f, layout_options AS lo WHERE " .
          "f.pid = ? AND f.encounter = ? AND f.formdir LIKE 'LBF%' AND " .
          "f.deleted = 0 AND f.form_id != ? AND " .
          "lo.form_id = f.formdir AND lo.source = 'E' AND lo.uor > 0)";
        $binds = [$patient_id, $encounter_id, $patient_id, $encounter_id, $formid];
        // echo "<!-- $where -->\n"; // debugging
        deleter_row_delete("shared_attributes", $where, $binds);
    } elseif ($formdir == 'procedure_order') {
        $tres = QueryUtils::sqlStatementThrowException("SELECT procedure_report_id FROM procedure_report " .
        "WHERE procedure_order_id = ?", [$formid]);
        while ($trow = QueryUtils::fetchArrayFromResultSet($tres)) {
            $reportid = (int)$trow['procedure_report_id'];
            deleter_row_delete("procedure_result", "procedure_report_id = ?", [$reportid]);
        }

        deleter_row_delete("procedure_report", "procedure_order_id = ?", [$formid]);
        deleter_row_delete("procedure_order_code", "procedure_order_id = ?", [$formid]);
        deleter_row_delete("procedure_order", "procedure_order_id = ?", [$formid]);
    } elseif ($formdir == 'physical_exam') {
        deleter_row_delete("form_$formdir", "forms_id = ?", [$formid]);
    } elseif ($formdir == 'eye_mag') {
        $tables = ['form_eye_base','form_eye_hpi','form_eye_ros','form_eye_vitals',
            'form_eye_acuity','form_eye_refraction','form_eye_biometrics',
            'form_eye_external', 'form_eye_antseg','form_eye_postseg',
            'form_eye_neuro','form_eye_locking','form_eye_mag_orders'];
        foreach ($tables as $table_name) {
            deleter_row_delete($table_name, "id = ?", [$formid]);
        }
        deleter_row_delete("form_eye_mag_impplan", "form_id = ?", [$formid]);
        deleter_row_delete("form_eye_mag_wearing", "FORM_ID = ?", [$formid]);
    } else {
        deleter_row_delete("form_$formdir", "id = ?", [$formid]);
    }
}

// Delete a specified document including its associated relations.
//  Note the specific file is not deleted (instead flagged as deleted), since required to keep file for
//   ONC certification purposes.
//
function delete_document($document): void
{
    QueryUtils::sqlStatementThrowException("UPDATE `documents` SET `deleted` = 1 WHERE id = ?", [$document]);
    deleter_row_delete("categories_to_documents", "document_id = ?", [$document]);
    deleter_row_delete("gprelations", "type1 = 1 AND id1 = ?", [$document]);
}
?>
<html>
<head>
    <?php Header::setupHeader('opener'); ?>
<title><?php echo xlt('Delete Patient, Encounter, Form, Issue, Document, Payment, Billing or Transaction'); ?></title>

<script>
function submit_form() {
    top.restoreSession();
    document.deletefrm.submit();
}

// Javascript function for closing the popup
function popup_close() {
    dlgclose();
}
</script>
</head>

<body>
    <div class="container mt-3">
        <?php
        // If the delete is confirmed...
        //
        if (!empty($_POST['form_submit'])) {
            CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

            if ($deletion->kind === DeletionKind::Patient) {
                if (!AclMain::aclCheckCore('admin', 'super') || !OEGlobalsBag::getInstance()->getBoolean('allow_pat_delete')) {
                    AccessDeniedHelper::deny('Unauthorized patient deletion attempt');
                }

                // The patient's referrals' open Tasks are cancelled first, while their rows still say which they
                // are, and before anything is deleted, so a failure here leaves the patient whole.
                $deletedBy = $session->get('authUserID');
                (new ReferralTaskService(new UserService()))->cancelForDeletedPatient($patient, is_numeric($deletedBy) ? (int)$deletedBy : null);
                deleter_row_modify("billing", "activity = 0", "pid = ?", [$patient]);
                deleter_row_modify("pnotes", "deleted = 1", "pid = ?", [$patient]);
                deleter_row_delete("prescriptions", "patient_id = ?", [$patient]);
                deleter_row_delete("claims", "patient_id = ?", [$patient]);
                delete_drug_sales($patient);
                deleter_row_delete("payments", "pid = ?", [$patient]);
                deleter_row_modify("ar_activity", "deleted = NOW()", "pid = ? AND deleted IS NULL", [$patient]);
                deleter_row_delete("openemr_postcalendar_events", "pc_pid = ?", [\OpenEMR\Services\AppointmentService::calendarPid($patient)]);
                deleter_row_delete("immunizations", "patient_id = ?", [$patient]);
                deleter_row_delete("issue_encounter", "pid = ?", [$patient]);
                deleter_row_delete("lists", "pid = ?", [$patient]);
                deleter_row_delete("transactions", "pid = ?", [$patient]);
                deleter_row_delete("employer_data", "pid = ?", [$patient]);
                deleter_row_delete("history_data", "pid = ?", [$patient]);
                deleter_row_delete("insurance_data", "pid = ?", [$patient]);
                deleter_row_delete("patient_history", "pid = ?", [$patient]);
                deleter_row_delete("patient_flag", "pid = ?", [$patient]);
                deleter_row_delete("patient_flag_history", "pid = ?", [$patient]);

                $res = QueryUtils::sqlStatementThrowException("SELECT * FROM forms WHERE pid = ?", [$patient]);
                while ($row = QueryUtils::fetchArrayFromResultSet($res)) {
                    deleter_row_delete("forms", "pid = ? AND form_id = ?", [$row['pid'], $row['form_id']]);
                    deleter_row_delete("form_encounter", "pid = ?", [$row['pid']]);
                }

                // Delete all documents for the patient.
                $res = QueryUtils::sqlStatementThrowException("SELECT id FROM documents WHERE foreign_id = ? AND deleted = 0", [$patient]);
                while ($row = QueryUtils::fetchArrayFromResultSet($res)) {
                    delete_document($row['id']);
                }

                deleter_row_delete("patient_data", "pid = ?", [$patient]);
            } elseif ($deletion->kind === DeletionKind::Encounter) {
                if (!AclMain::aclCheckCore('admin', 'super')) {
                    AccessDeniedHelper::deny('Unauthorized encounter deletion attempt');
                }

                deleter_row_modify("billing", "activity = 0", "encounter = ?", [$encounterid]);
                delete_drug_sales(0, $encounterid);
                deleter_row_modify("ar_activity", "deleted = NOW()", "encounter = ? AND deleted IS NULL", [$encounterid]);
                deleter_row_delete("claims", "encounter_id = ?", [$encounterid]);
                deleter_row_delete("issue_encounter", "encounter = ?", [$encounterid]);
                $res = QueryUtils::sqlStatementThrowException("SELECT * FROM forms WHERE encounter = ?", [$encounterid]);
                while ($row = QueryUtils::fetchArrayFromResultSet($res)) {
                    form_delete($row['formdir'], $row['form_id'], $row['pid'], $row['encounter']);
                }

                deleter_row_delete("forms", "encounter = ?", [$encounterid]);
            } elseif ($deletion->kind === DeletionKind::Form) {
                if (!AclMain::aclCheckCore('admin', 'super')) {
                    AccessDeniedHelper::deny('Unauthorized form deletion attempt');
                }

                $row = QueryUtils::querySingleRow("SELECT * FROM forms WHERE id = ?", [$formid]);
                $formdir = $row['formdir'];
                if (! $formdir) {
                    throw new \RuntimeException("There is no form with id '" . text((string) $formid) . "'");
                }
                form_delete($formdir, $row['form_id'], $row['pid'], $row['encounter']);
                deleter_row_delete("forms", "id = ?", [$formid]);
            } elseif ($deletion->kind === DeletionKind::Issue) {
                if (!AclMain::aclCheckCore('admin', 'super')) {
                    AccessDeniedHelper::deny('Unauthorized issue deletion attempt');
                }

                $ids = explode(",", $issue);
                foreach ($ids as $id) {
                    $id = (int) $id;
                    deleter_row_delete("issue_encounter", "list_id = ?", [$id]);
                    deleter_row_delete("lists_medication", "list_id = ?", [$id]);
                    deleter_row_delete("lists", "id = ?", [$id]);
                }
            } elseif ($deletion->kind === DeletionKind::Document) {
                if (!AclMain::aclCheckCore('patients', 'docs_rm')) {
                    AccessDeniedHelper::deny('Unauthorized document deletion attempt');
                }

                // Scope the delete to the submitted patient context — the
                // document's foreign_id must match document_pid. Mirrors the
                // read/download path pattern so a mutation stays inside the
                // caller's current patient rather than running against an
                // arbitrary document id.
                $documentRow = QueryUtils::querySingleRow(
                    "SELECT foreign_id FROM documents WHERE id = ?",
                    [$document]
                );
                $documentForeignId = is_array($documentRow) ? ($documentRow['foreign_id'] ?? null) : null;
                if (!is_numeric($documentForeignId) || (int) $documentForeignId !== $documentPid) {
                    AccessDeniedHelper::deny('Unauthorized document deletion attempt - patient context mismatch');
                }

                delete_document($document);
            } elseif ($deletion->kind === DeletionKind::Payment) {
                if (!AclMain::aclCheckCore('admin', 'super')) {
                    // allow biller to delete misapplied payments
                    if (!AclMain::aclCheckCore('acct', 'bill')) {
                        AccessDeniedHelper::deny('Unauthorized payment deletion attempt');
                    }
                }

                [$patient_id, $timestamp, $session_ids] = $deletion->paymentParts();
                $timestamp = decorateString('....-..-.. ..:..:..', $timestamp);
                $payres = QueryUtils::sqlStatementThrowException("SELECT * FROM payments WHERE " .
                "pid = ? AND dtime = ?", [$patient_id, $timestamp]);
                /** @var list<array{id: int, encounter: int}> $paymentRows */
                $paymentRows = [];
                while ($payrow = QueryUtils::fetchArrayFromResultSet($payres)) {
                    $paymentIdValue = $payrow['id'] ?? null;
                    if (is_int($paymentIdValue)) {
                        $paymentId = $paymentIdValue;
                    } elseif (is_string($paymentIdValue) && ctype_digit($paymentIdValue)) {
                        $paymentId = (int) $paymentIdValue;
                    } else {
                        throw new \RuntimeException(xlt('Unable to identify a payment row for deletion.'));
                    }

                    $encounterValue = $payrow['encounter'] ?? null;
                    if (is_int($encounterValue)) {
                        $encounterId = $encounterValue;
                    } elseif (is_string($encounterValue) && ctype_digit($encounterValue)) {
                        $encounterId = (int) $encounterValue;
                    } else {
                        throw new \RuntimeException(xlt('Unable to identify a payment encounter for deletion.'));
                    }

                    $paymentRows[] = ['id' => $paymentId, 'encounter' => $encounterId];
                }

                /** @var list<array{id: int, encounter: int, session_id: int}> $deletionRows */
                $deletionRows = [];
                $usedSessionIds = [];
                if (count($paymentRows) !== count($session_ids)) {
                    throw new \RuntimeException(xlt('Unable to match this receipt to its payment sessions.'));
                }

                foreach ($paymentRows as $paymentRow) {
                    $matchedSessionIds = [];
                    foreach ($session_ids as $sessionId) {
                        if (in_array($sessionId, $usedSessionIds, true)) {
                            continue;
                        }

                        $sessionRow = QueryUtils::querySingleRow(
                            "SELECT session_id FROM ar_session WHERE patient_id = ? AND session_id = ?",
                            [$patient_id, $sessionId]
                        );
                        if (!is_array($sessionRow)) {
                            continue;
                        }

                        if ($paymentRow['encounter'] === 0) {
                            $matchedSessionIds[] = $sessionId;
                            continue;
                        }

                        $activityRow = QueryUtils::querySingleRow(
                            <<<'SQL'
                                SELECT session_id
                                FROM ar_activity
                                WHERE pid = ?
                                    AND encounter = ?
                                    AND session_id = ?
                                    AND deleted IS NULL
                                    AND payer_type = 0
                                    AND pay_amount != 0.00
                                    AND adj_amount = 0.00
                                SQL,
                            [$patient_id, $paymentRow['encounter'], $sessionId]
                        );
                        if (is_array($activityRow)) {
                            $matchedSessionIds[] = $sessionId;
                        }
                    }

                    if (count($matchedSessionIds) !== 1) {
                        throw new \RuntimeException(xlt('Unable to match this receipt to its payment sessions.'));
                    }

                    $sessionId = $matchedSessionIds[0];
                    $usedSessionIds[] = $sessionId;
                    $deletionRows[] = [
                        'id' => $paymentRow['id'],
                        'encounter' => $paymentRow['encounter'],
                        'session_id' => $sessionId,
                    ];
                }

                if (count($usedSessionIds) !== count($session_ids)) {
                    throw new \RuntimeException(xlt('Unable to match this receipt to its payment sessions.'));
                }

                foreach ($deletionRows as $deletionRow) {
                    if ($deletionRow['encounter'] !== 0) {
                        deleter_row_modify(
                            "ar_activity",
                            "deleted = NOW()",
                            "pid = ? AND encounter = ? AND deleted IS NULL AND " .
                            "payer_type = 0 AND pay_amount != 0.00 AND adj_amount = 0.00 AND session_id = ?",
                            [$patient_id, $deletionRow['encounter'], $deletionRow['session_id']]
                        );
                    }
                    deleter_row_delete(
                        "ar_session",
                        "patient_id = ? AND session_id = ?",
                        [$patient_id, $deletionRow['session_id']]
                    );
                    deleter_row_delete("payments", "id = ?", [$deletionRow['id']]);
                }
            } elseif ($deletion->kind === DeletionKind::Billing) {
                if (!AclMain::aclCheckCore('acct', 'disc')) {
                    AccessDeniedHelper::deny('Unauthorized billing deletion attempt');
                }

                [$patient_id, $encounter_id] = $deletion->billingPatientAndEncounter();

                deleter_row_modify(
                    "ar_activity",
                    "deleted = NOW()",
                    "pid = ? AND encounter = ? AND deleted IS NULL",
                    [$patient_id, $encounter_id]
                );

                // Looks like this deletes all ar_session rows that have no matching ar_activity rows.
                QueryUtils::sqlStatementThrowException(
                    "DELETE ar_session FROM ar_session LEFT JOIN " .
                    "ar_activity ON ar_session.session_id = ar_activity.session_id AND ar_activity.deleted IS NULL " .
                    "WHERE ar_activity.session_id IS NULL"
                );

                deleter_row_modify(
                    "billing",
                    "activity = 0",
                    "pid = ? AND " .
                    "encounter = ? AND " .
                    "code_type = 'COPAY' AND " .
                    "activity = 1",
                    [$patient_id, $encounter_id]
                );
                QueryUtils::sqlStatementThrowException("UPDATE form_encounter SET last_level_billed = 0, " .
                "last_level_closed = 0, stmt_count = 0, last_stmt_date = NULL " .
                "WHERE pid = ? AND encounter = ?", [$patient_id, $encounter_id]);
                QueryUtils::sqlStatementThrowException("UPDATE drug_sales SET billed = 0 WHERE " .
                "pid = ? AND encounter = ?", [$patient_id, $encounter_id]);
                BillingUtilities::updateClaim(true, $patient_id, $encounter_id, -1, -1, 1, 0, ''); // clears for rebilling
            } elseif ($deletion->kind === DeletionKind::Transaction) {
                if (!AclMain::aclCheckCore('admin', 'super')) {
                    AccessDeniedHelper::deny('Unauthorized transaction deletion attempt');
                }

                // A referral's open Tasks are cancelled while its row still says which they are.
                $deletedBy = $session->get('authUserID');
                (new ReferralTaskService(new UserService()))->cancelForDeletedReferral($transaction, is_numeric($deletedBy) ? (int)$deletedBy : null);
                deleter_row_delete("transactions", "id = ?", [$transaction]);
            } else {
                throw new \RuntimeException("Nothing was recognized to delete!");
            }

            if (! $info_msg) {
                $info_msg = xl('Delete successful.');
            }

        // Close this window and tell our opener that it's done.
        // If SQL debugging is enabled, preserve the output in the dialog but
        // still notify the caller immediately so its view can refresh.
            echo "<script>\n";
            $hideSql = OEGlobalsBag::getInstance()->getBoolean('sql_string_no_show_screen');
            if (!$encounterid) {
                if ($info_msg) {
                    echo "let message = " . js_escape($info_msg) . ";
                    (async (message, time) => {
                    await asyncAlertMsg(message, time, 'success', 'lg');
                    })(message, 2000)
                    .then(res => {";
                    if ($hideSql) {
                        echo "dlgclose();";
                    } else {
                        echo "if (opener && typeof opener.imdeleted === 'function') { opener.imdeleted(false); }";
                    }
                    echo "});";
                    if ($hideSql) {
                        echo " opener.dlgSetCallBack('imdeleted', false);\n";
                    }
                } else {
                    if ($hideSql) {
                        echo " dlgclose('imdeleted', false);\n";
                    } else {
                        echo " if (opener && typeof opener.imdeleted === 'function') { opener.imdeleted(false); }\n";
                    }
                }
            } else {
                if ($hideSql) {
                    echo " dlgclose('imdeleted', " . js_escape($encounterid) . ");\n";
                } else {
                    echo " if (opener && typeof opener.imdeleted === 'function') { opener.imdeleted(" . js_escape($encounterid) . "); }\n";
                }
            }
            echo "</script></body></html>\n";
            exit();
        }
        ?>

        <?php
            $deleteQuery = $deletion->queryParameters();
            $deleteQuery['csrf_token_form'] = CsrfUtils::collectCsrfToken(session: $session);
            $deleteAction = 'deleter.php?' . http_build_query($deleteQuery, '', '&', PHP_QUERY_RFC3986);
            $recordCount = $deletion->recordCount();
            $recordNoun = match ($deletion->kind) {
                DeletionKind::Patient => xl('patient'),
                DeletionKind::Encounter => xl('encounter'),
                DeletionKind::Form => xl('form'),
                DeletionKind::Issue => $recordCount > 1 ? xl('issues') : xl('issue'),
                DeletionKind::Document => xl('document'),
                DeletionKind::Payment => xl('payment'),
                DeletionKind::Billing => xl('invoice'),
                DeletionKind::Transaction => xl('transaction'),
            };
            $msg = xl('You have selected to delete') . ' ' . $recordCount . ' ' . $recordNoun
                . '. ' . xl('Are you sure you want to continue?');
            ?>
        <form method='post' name="deletefrm" action='<?php echo attr($deleteAction); ?>'>
            <input type="hidden" name="csrf_token_form"
                value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
            <p>
            <?php echo text($msg); ?>
            </p>
            <div class="btn-group">
                <button onclick="submit_form()" class="btn btn-sm btn-primary mr-2"><?php echo xlt('Yes'); ?></button>
                <button type="button" class="btn btn-sm btn-secondary" onclick="popup_close();"><?php echo xlt('No');?></button>
            </div>
            <input type='hidden' name='form_submit' value='delete'/>
        </form>
    </div>
</body>
</html>
