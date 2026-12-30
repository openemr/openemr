<?php

/**
 * This file is used to add an item to the list_options table
 *
 * OUTPUT
 *   on error = NULL
 *   on success = JSON data, array of "value":"title" for new list of options
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jason Morrill <jason@italktech.net>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Daniel Ehrlich <daniel.ehrlich1@gmail.com>
 * @copyright Copyright (c) 2009 Jason Morrill <jason@italktech.net>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Daniel Ehrlich <daniel.ehrlich1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Lists\DatabaseListItemAddLookup;
use OpenEMR\Services\Lists\ListItemAddPolicy;
use OpenEMR\Services\PatientFinder\PatientFinderColumnList;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$query = CurrentRequest::get()->query;
// verify csrf
if (!CsrfUtils::verifyCsrfToken($query->getString('csrf_token_form'), session: $session)) {
    echo json_encode(["error" => xl('Authentication Error') ]);
    CsrfUtils::csrfNotVerified(false);
}

// set the values for the new list item
$is_default = 0;
$list_id = $query->getString('listid');
$title = trim($query->getString('newitem'));
$option_id = trim($query->getString('newitem_abbr'));
$option_value = 0;

// check for required values
if ($list_id === "" || $title === "" || $option_id === "") {
    exit;
}

// Only lists shown with an Add button, and only for users the button is shown to.
$listItemAddPolicy = new ListItemAddPolicy(new DatabaseListItemAddLookup(), OEGlobalsBag::getInstance());
if (!$listItemAddPolicy->allows($list_id)) {
    AccessDeniedHelper::deny('addlistitem.php: list add permission required', format: AccessDeniedResponseFormat::Json);
}

// The Patient Finder's column lists store `option_id` values the finder turns into
// SQL: its Name column, a combined column it builds itself, or a `patient_data`
// column. Validate the identifier at the write seam so stored rows always resolve.
// `escape_sql_column_name()` short-circuits `*` without checking the schema, so
// isValidColumnId() rejects that before the schema check.
if (PatientFinderColumnList::isColumnList($list_id)) {
    $isPatientDataField = static function (string $field): bool {
        try {
            escape_sql_column_name($field, ['patient_data'], false, true);
            return true;
        } catch (SqlQueryException) {
            return false;
        }
    };
    $moduleColumnKeys = PatientFinderColumnList::tryFrom($list_id)
        ?->moduleColumnKeys(OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()) ?? [];
    if (!PatientFinderColumnList::isValidColumnId($option_id, $isPatientDataField, $moduleColumnKeys)) {
        echo json_encode(["error" => xl('Invalid column name')]);
        exit;
    }
}

// make sure we're not adding a duplicate title or id
$exists_title = sqlQuery("SELECT * FROM list_options WHERE " .
    " list_id= ? " .
    " and title = ? AND activity = 1", [$list_id, $title]);
if ($exists_title) {
    echo json_encode(["error" => xl('Record already exist') ]);
    exit;
}

$exists_id = sqlQuery("SELECT * FROM list_options WHERE " .
    " list_id= ?" .
    " AND option_id = ? AND activity = 1", [$list_id, $option_id]);
if ($exists_id) {
    echo json_encode(["error" => xl('Record already exist') ]);
    exit;
}

// determine the sequential order of the new item,
// it should be the maximum number for the specified list plus one
$seq = 0;
$row = sqlQuery("SELECT max(seq) as maxseq FROM list_options WHERE list_id = ? AND activity = 1", [$list_id]);
$seq = $row['maxseq'] + 1;

// add the new list item
$rc = sqlInsert("INSERT INTO list_options ( " .
    "list_id, option_id, title, seq, is_default, option_value ) VALUES ( ?, ?, ?, ?, ?, ? )", [$list_id, $option_id, $title, $seq, $is_default, $option_value]);

// return JSON data of list items on success
echo '{ "error":"", "options": [';
// send the 'Unassigned' empty variable
echo '{"id":"","title":' . xlj('Unassigned') . '}';
$comma = ",";
$lres = sqlStatement("SELECT * FROM list_options WHERE list_id = ? AND activity = 1 ORDER BY seq", [$list_id]);
$language_choice = $session->get('language_choice');
while ($lrow = sqlFetchArray($lres)) {
    echo $comma;
    echo '{"id":' . js_escape($lrow['option_id']) . ',';

    // translate title if translate-lists flag set and not english
    if (OEGlobalsBag::getInstance()->getBoolean('translate_lists') && $language_choice > 1) {
        echo '"title":' . xlj($lrow['title']) . '}';
    } else {
        echo '"title":' . js_escape($lrow['title']) . '}';
    }
}

echo "]}";
exit;
