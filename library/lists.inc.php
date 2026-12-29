<?php

/**
 * Issue list functions and data structure building.
 *
 * The data structure is the $ISSUE_TYPES array.
 * The $ISSUE_TYPES array is built from the issue_types sql table and provides
 * abstraction of issue types to allow customization.
 * <pre>Attributes of the $ISSUE_TYPES array are:
 *  key - The identifier. (Do NOT create element with token 'prescription_erx' since this is reserved by NewCropRx Module that leverages lists_touch table to support MU calculations)
 *  0   - The plural title.
 *  1   - The singular title.
 *  2   - The abbreviated title (one letter abbreviation).
 *  3   - Style ('0 - Normal; 1 - Simplified: only title, start date, comments and an Active checkbox;no diagnosis, occurrence, end date, referred-by or sports fields.; 2 - Football Injury; 3 and 4 are IPPF specific)
 *  4   - Force show this issue category in the patient summary screen even if empty (setting to 1 will force it to show and setting it to 0 will turn this off).
 *  5   - ACO for this type, for example "patients|med".
 *
 * Note there is a mechanism to show whether a category is explicitly set to
 * 'Nothing' via the getListTouch() and setListTouch() functions that store
 * applicable information in the lists_touch sql table.
 *
 *  </pre>
 *
 * @package   OpenEMR
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Teny <teny@zhservices.com>
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientIssuesService;

/**
 * The `lists` row with this id, or false when there is none.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::getOneById(). A service can't
 *             take the raw SQL column list in $cols. Nothing in OpenEMR calls it. Scheduled for
 *             removal no earlier than 8.8.0.
 */
function getListById($id, $cols = "*")
{
    Deprecation::emit('getListById() is deprecated; use ' . PatientIssuesService::class . '::getOneById().');
    return sqlQuery("select " . escape_sql_column_name(process_cols_escape($cols), ['lists']) . " from lists where id=? order by date DESC limit 0,1", [$id]);
}

/**
 * Creates a `lists` row for the session's user and group, and returns its id.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::createIssue(), which also
 *             checks the issue type and dispatches the save events. Nothing in OpenEMR calls it.
 *             Scheduled for removal no earlier than 8.8.0.
 */
function addList($pid, $type, $title, $comments, $activity = "1")
{
    Deprecation::emit('addList() is deprecated; use ' . PatientIssuesService::class . '::createIssue().');
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    return sqlInsert("insert into lists (date, pid, type, title, activity, comments, user, groupname) values (NOW(), ?, ?, ?, ?, ?, ?, ?)", [$pid, $type, $title, $activity, $comments, $session->get('authUser'), $session->get('authProvider')]);
}

/**
 * Sets the `activity` flag of a `lists` row to 0.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::updateIssue(), which also
 *             checks the issue type and dispatches the save events. Nothing in OpenEMR calls it.
 *             Scheduled for removal no earlier than 8.8.0.
 */
function disappearList($id): bool
{
    Deprecation::emit('disappearList() is deprecated; use ' . PatientIssuesService::class . '::updateIssue().');
    sqlStatement("update lists set activity = '0' where id=?", [$id]);
    return true;
}

/**
 * Sets the `activity` flag of a `lists` row to 1.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::updateIssue(), which also
 *             checks the issue type and dispatches the save events. Nothing in OpenEMR calls it.
 *             Scheduled for removal no earlier than 8.8.0.
 */
function reappearList($id): bool
{
    Deprecation::emit('reappearList() is deprecated; use ' . PatientIssuesService::class . '::updateIssue().');
    sqlStatement("update lists set activity = '1' where id=?", [$id]);
    return true;
}

/**
 * The `lists_touch` timestamp for a patient/type; false when $patient_id is not int|string or
 * unmatched. The body lives in PatientIssuesService; see the migration tracker, openemr/openemr#11674.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::getListTouch(). Nothing in
 *             OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function getListTouch($patient_id, $type)
{
    Deprecation::emit('getListTouch() is deprecated; use ' . PatientIssuesService::class . '::getListTouch().');
    if (!is_int($patient_id) && !is_string($patient_id)) {
        return false;
    }
    $type = is_scalar($type) ? (string) $type : '';

    return PatientIssuesService::getListTouch($patient_id, $type) ?? false;
}

/**
 * Records that a patient/type combination has been touched, unless already touched; does
 * nothing when $patient_id is not int|string. The body lives in PatientIssuesService.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\PatientIssuesService::setListTouch(). Nothing in
 *             OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function setListTouch($patient_id, $type): void
{
    Deprecation::emit('setListTouch() is deprecated; use ' . PatientIssuesService::class . '::setListTouch().');
    if (!is_int($patient_id) && !is_string($patient_id)) {
        return;
    }
    $type = is_scalar($type) ? (string) $type : '';

    PatientIssuesService::setListTouch($patient_id, $type);
}
