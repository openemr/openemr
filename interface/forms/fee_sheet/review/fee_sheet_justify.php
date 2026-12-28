<?php

/**
 * Controller for fee sheet justification AJAX requests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../../globals.php");
require_once("fee_sheet_queries.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputBool;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Forms\FeeSheet\Review\CodeInfo;
use OpenEMR\Forms\FeeSheet\Review\ReviewCodes;

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::deny('Unauthorized access to fee sheet justification');
}

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$post = CurrentRequest::get()->request;
$req_pid = InputInt::of($post, 'pid') ?? 0;
$req_encounter = InputInt::of($post, 'encounter') ?? 0;
$task = InputString::of($post, 'task');
$billing_id = InputInt::of($post, 'billing_id') ?? 0;
$skip_issues = InputBool::of($post, 'skip_issues') ?? false;
$diags_raw = InputString::of($post, 'diags');

switch ($task) {
    case 'retrieve':
        $retval = [];
        $patient = issue_diagnoses($req_pid, $req_encounter);
        $common = (new ReviewCodes())->mostCommonDiagnoses();
        $retval['patient'] = $patient;
        $retval['common'] = $common;
        $retval['current'] = (new ReviewCodes())->forEncounter($req_encounter)['diagnoses'];
        echo json_encode($retval);
        return;
    case 'update':
        $diags = [];
        $json_diags = [];
        if (is_string($diags_raw)) {
            $decoded = json_decode($diags_raw);
            $json_diags = is_array($decoded) ? $decoded : [];
        }

        foreach ($json_diags as $diag) {
            $new_diag = new CodeInfo($diag->{'code'}, $diag->{'code_type'}, $diag->{'description'});
            if (isset($diag->{'prob_id'})) {
                $new_diag->db_id = $diag->{'prob_id'};
            } else {
                $new_diag->db_id = null;
                $new_diag->create_problem = $diag->{'create_problem'};
            }

            $diags[] = $new_diag;
        }

        $database->StartTrans();
        create_diags($req_pid, $req_encounter, $diags);
        if (!$skip_issues) {
            update_issues($req_pid, $req_encounter, $diags);
        }
        update_justify($req_pid, $req_encounter, $diags, $billing_id);
        $database->CompleteTrans();
        break;
}
