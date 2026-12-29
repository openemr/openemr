<?php

/**
 * Transaction functions: rows of `transactions` with their form fields in `lbt_data`. All are
 * deprecated in favor of PatientTransactionService; see the migration tracker, openemr/openemr#11674.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientTransactionService;

/**
 * The transaction with this id, with its `lbt_data` fields, or false when there is none.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientTransactionService::getTransById(), which
 *             returns null when there is none. A service can't take the raw SQL column list in
 *             $cols. Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function getTransById($id, $cols = "*")
{
    Deprecation::emit('getTransById() is deprecated; use ' . PatientTransactionService::class . '::getTransById().');
    $row = sqlQuery("SELECT " . escape_sql_column_name(process_cols_escape($cols), ['transactions']) . " FROM transactions WHERE id = ?", [$id]);
    $fres = sqlStatement("SELECT field_id, field_value FROM lbt_data WHERE form_id = ?", [$id]);
    while ($frow = sqlFetchArray($fres)) {
        $row[$frow['field_id']] = $frow['field_value'];
    }

    return $row;
}

/**
 * The patient's transactions, most recent date first, each with its `lbt_data` fields.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientTransactionService::getTransByPid(). A
 *             service can't take the raw SQL column list in $cols. Nothing in OpenEMR calls it.
 *             Scheduled for removal no earlier than 8.8.0.
 */
function getTransByPid($pid, $cols = "*"): array
{
    Deprecation::emit('getTransByPid() is deprecated; use ' . PatientTransactionService::class . '::getTransByPid().');
    $res = sqlStatement("select " . escape_sql_column_name(process_cols_escape($cols), ['transactions']) . " from transactions where pid = ? " .
    "order by date DESC", [$pid]);

    $all = [];

    for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
        $fres = sqlStatement(
            "SELECT field_id, field_value FROM lbt_data WHERE form_id = ?",
            [$row['id']]
        );
        while ($frow = sqlFetchArray($fres)) {
              $row[$frow['field_id']] = $frow['field_value'];
        }

        $all[$iter] = $row;
    }

    return $all;
}

/**
 * Creates a transaction and its `body` field for the session's user and group, and returns its id.
 * $status and $assigned_to have no effect.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientTransactionService::insert(), which also
 *             saves atomically and creates a referral's FHIR Task. Nothing in OpenEMR calls it.
 *             Scheduled for removal no earlier than 8.8.0.
 */
function newTransaction(
    $pid,
    $body,
    $title,
    $authorized = "0",
    $status = "1",
    $assigned_to = "*"
) {
    Deprecation::emit('newTransaction() is deprecated; use ' . PatientTransactionService::class . '::insert().');
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $id = sqlInsert(
        "INSERT INTO transactions (date, title, pid, user, groupname, authorized) VALUES (NOW(), ?, ?, ?, ?, ?)",
        [$title ?? '', $pid, $session->get('authUser') ?? '', $session->get('authProvider') ?? '', $authorized]
    );
    sqlStatement(
        "INSERT INTO lbt_data (form_id, field_id, field_value) VALUES (?, ?, ?)",
        [$id, 'body', $body]
    );
    return $id;
}

/**
 * Sets the `authorized` flag of a transaction.
 *
 * @deprecated since 8.7.0, with no replacement: nothing in OpenEMR calls it, and the authorizations
 *             screens set the flag themselves. Scheduled for removal no earlier than 8.8.0.
 */
function authorizeTransaction($id, $authorized = "1"): void
{
    Deprecation::emit('authorizeTransaction() is deprecated and has no replacement.');
    sqlQuery("update transactions set authorized = ? where " .
    "id = ?", [$authorized, $id]);
}
