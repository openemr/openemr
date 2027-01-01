<?php

/**
 * Deprecated delegators, kept for code outside OpenEMR that still calls the BatchCom
 * convenience functions. The bodies live in BatchComService; see the migration
 * tracker, openemr/openemr#11674.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Andres Paglayan <andres@paglayan.com>
 * @author  Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @copyright Copyright (c) 2005 Andres Paglayan <andres@paglayan.com>
 * @copyright Copyright (c) 2017 Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Services\BatchComService;

/**
 * Whether $date is an acceptable BatchCom date filter; see
 * BatchComService::checkDateFormat().
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::checkDateFormat().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function check_date_format($date): bool
{
    Deprecation::emit('check_date_format() is deprecated; use ' . BatchComService::class . '::checkDateFormat().');
    return BatchComService::checkDateFormat($date);
}

/**
 * Whether $age is an acceptable BatchCom age filter; see BatchComService::checkAge().
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::checkAge().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function check_age($age): bool
{
    Deprecation::emit('check_age() is deprecated; use ' . BatchComService::class . '::checkAge().');
    return BatchComService::checkAge($age);
}

/**
 * Whether $select is one of $array, compared strictly; see
 * BatchComService::checkSelect(). A non-array $array matches nothing.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::checkSelect().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function check_select($select, $array): bool
{
    Deprecation::emit('check_select() is deprecated; use ' . BatchComService::class . '::checkSelect().');
    if (!is_array($array)) {
        return false;
    }
    return BatchComService::checkSelect($select, $array);
}

/**
 * The keyword that joins the next condition to a query under construction; see
 * BatchComService::whereOrAnd().
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::whereOrAnd().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function where_or_and($and): string
{
    Deprecation::emit('where_or_and() is deprecated; use ' . BatchComService::class . '::whereOrAnd().');
    return BatchComService::whereOrAnd($and);
}

/**
 * Records a sent BatchCom email in the batchcom table; see
 * BatchComService::registerEmail().
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::registerEmail().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function register_email($patient_id, $sent_by, $msg_type, $msg_subject, $msg_text): void
{
    Deprecation::emit('register_email() is deprecated; use ' . BatchComService::class . '::registerEmail().');
    BatchComService::registerEmail($patient_id, $sent_by, $msg_type, $msg_subject, $msg_text);
}

/**
 * Sends the BatchCom CSV download for $sql_result and exits, as it always has; the
 * body and headers come from BatchComService::generateCsv(). A $sql_result that is
 * not a record set downloads an empty file.
 *
 * @deprecated since 8.7.0; use OpenEMR\Services\BatchComService::generateCsv().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function generate_csv($sql_result): void
{
    Deprecation::emit('generate_csv() is deprecated; use ' . BatchComService::class . '::generateCsv().');
    $response = BatchComService::generateCsv($sql_result instanceof ADORecordSet ? $sql_result : false);
    header('Pragma: private');
    header('Cache-control: private, must-revalidate');
    header("Content-type: text/comma-separated-values");
    header('Content-Disposition: ' . $response->headers->get('Content-Disposition'));
    print $response->getContent();
    exit();
}
