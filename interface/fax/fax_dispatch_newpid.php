<?php

/**
 * Returns JavaScript that fills the fax dispatch page's list of the selected
 * patient's recent encounters. Invoked via jQuery getScript() from fax_dispatch.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2008, 2010 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once("../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;

CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

// Filing a fax needs patients/docs (the fax menu permission), and the list
// below shows encounter reasons, which need encounters/notes.
if (!AclMain::aclCheckCore('patients', 'docs') || !AclMain::aclCheckCore('encounters', 'notes')) {
    AccessDeniedHelper::deny('ACL check failed for patients/docs and encounters/notes: Fax encounter list');
}

$rows = QueryUtils::fetchRecords(
    "SELECT date, encounter, reason FROM form_encounter " .
    "WHERE pid = ? " .
    "ORDER BY date DESC, encounter DESC LIMIT 10",
    [CurrentRequest::get()->query->getInt('p')]
);

echo "var s = document.forms[0].form_copy_sn_visit;\n";
echo "s.options.length = 0;\n";

foreach ($rows as $row) {
    $date = is_string($row['date'] ?? null) ? $row['date'] : '';
    $reason = is_string($row['reason'] ?? null) ? $row['reason'] : '';
    $encounter = is_scalar($row['encounter'] ?? null) ? (string) $row['encounter'] : '';
    echo "s.options[s.options.length] = new Option(" .
    "'" . attr(substr($date, 0, 10)) . " " .
    attr(strtr(substr($reason, 0, 40), "\r\n", "  ")) . "', " .
    "'" . attr($encounter) . "'" .
    ");\n";
}
