<?php

/**
 * Converts an IPPF database from a release before 2009-08-27 to UTF-8 and
 * turns its GCAC issues into visit forms. Run it after sql_upgrade.php, as
 * an administrator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2009 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// Disable PHP timeout.  This will not work in safe mode.
ini_set('max_execution_time', '0');

require_once('interface/globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Services\FormService;
use OpenEMR\Services\Utils\UpgradeLock;
use Symfony\Component\HttpFoundation\Response;

if (!AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for admin/super: IPPF Upgrade', xl('OpenEMR IPPF Upgrade'));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$request = CurrentRequest::get();
if ($request->isMethod('POST')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, $session, dieOnFail: true);
}

// Run one upgrade at a time for the site. While another run holds the lock,
// the administrator sees that instead of the Convert Database button.
$upgradeLock = UpgradeLock::forSiteDatabase();
$converting = (InputString::of($request->request, 'form_submit') ?? '') !== '';
if ($converting ? !$upgradeLock->acquire('ippf_upgrade.php') : $upgradeLock->heldByAnotherRun()) {
    (new Response(
        ServiceContainer::getTwig()->render('core/upgrade-busy.html.twig', ['siteId' => $session->get('site_id')]),
        Response::HTTP_CONFLICT,
    ))->send();
    return;
}
if (!$converting) {
    (new Response(ServiceContainer::getTwig()->render(
        'core/ippf-upgrade.html.twig',
        ['csrfToken' => CsrfUtils::collectCsrfToken($session)],
    )))->send();
    return;
}
register_shutdown_function($upgradeLock->release(...));

$verbose = 0;
$debug = 0;
$insert_count = 0;

// Create a visit form from an abortion issue.  This may be called
// multiple times for a given issue.
//
function do_visit_form($irow, $encounter, $first): void
{
    global $insert_count, $debug, $verbose;

    $pid = $irow['pid'];

  // If a gcac form already exists for this visit, get out.
    $row = sqlQuery("SELECT COUNT(*) AS count FROM forms WHERE " .
    "pid = '$pid' AND encounter = '$encounter' AND " .
    "formdir = 'LBFgcac' AND deleted = 0");
    if ($row['count']) {
        echo "<br />*** Visit $pid.$encounter skipped, already has a GCAC visit form ***\n";
        return;
    }

    $a = [
    'client_status' => $irow['client_status'],
    'in_ab_proc'    => $irow['in_ab_proc'],
    'ab_location'   => $irow['ab_location'],
    'complications' => $irow['fol_compl'],
    'contrameth'    => $irow['contrameth'],
    ];

  // logic that applies only to the first related visit
    if ($first) {
        if ($a['ab_location'] == 'ma') {
            $a['ab_location'] = 'proc';
        }

        $a['complications'] = $irow['rec_compl'];
        $a['contrameth'] = '';
    }

    $newid = 0;
    $didone = false;
    foreach ($a as $field_id => $value) {
        if ($value !== '') {
            if ($newid) {
                $query = "INSERT INTO lbf_data " .
                "( form_id, field_id, field_value ) " .
                " VALUES ( '$newid', '$field_id', '$value' )";
                if ($verbose) {
                    echo "<br />$query\n";
                }

                if (!$debug) {
                    sqlStatement($query);
                }
            } else {
                $query = "INSERT INTO lbf_data " .
                "( field_id, field_value ) " .
                " VALUES ( '$field_id', '$value' )";
                if ($verbose) {
                    echo "<br />$query\n";
                }

                if (!$debug) {
                    $newid = sqlInsert($query);
                }
            }

            $didone = true;
        }
    }

    if ($newid && !$debug) {
        (new FormService())->addForm($encounter, 'IPPF GCAC', $newid, 'LBFgcac', $pid, 1);
        ++$insert_count;
    }

    if (!$didone) {
        echo "<br />*** Empty issue skipped for visit $pid.$encounter ***\n";
    }
}
?>
<html>
<head>
    <title>OpenEMR IPPF Upgrade</title>
    <?php Header::setupHeader(); ?>
</head>
<body>
    <div class="container mt-3">
        <div class="row">
            <div class="col-12">
                <h2>OpenEMR IPPF Upgrade</h2>
            </div>
        </div>
        <div class="jumbotron p-4">
            <?php
            if (!empty($_POST['form_submit'])) {
            // If database is not utf8, convert it.
                $charset = QueryUtils::fetchSingleValue(
                    <<<'SQL'
                    SELECT DEFAULT_CHARACTER_SET_NAME AS charset_name
                    FROM information_schema.SCHEMATA
                    WHERE SCHEMA_NAME = DATABASE()
                    SQL,
                    'charset_name',
                );
                if (!is_string($charset) || !str_starts_with($charset, 'utf8')) {
                    echo "<br />Converting database to UTF-8 encoding...";
                    foreach (QueryUtils::listTables() as $table) {
                        $query = 'ALTER TABLE ' . QueryUtils::escapeTableName($table) . ' CONVERT TO CHARACTER SET utf8';
                        if ($verbose) {
                            echo "<br />$query\n";
                        }

                        sqlStatement($query);
                    }

                    // With no name, ALTER DATABASE changes the connection's current database.
                    $query = 'ALTER DATABASE CHARACTER SET utf8';
                    if ($verbose) {
                        echo "<br />$query\n";
                    }

                    sqlStatement($query);
                    echo "<br />&nbsp;\n";
                }

                $ires = sqlStatement("SELECT " .
                "l.pid, l.id, l.type, l.begdate, l.title, " .
                "g.client_status, g.in_ab_proc, g.ab_location, " .
                "g.rec_compl, g.contrameth, g.fol_compl " .
                "FROM lists AS l " .
                "JOIN lists_ippf_gcac AS g ON l.type = 'ippf_gcac' AND g.id = l.id " .
                "ORDER BY l.pid, l.begdate");

                while ($irow = sqlFetchArray($ires)) {
                    $patient_id = $irow['pid'];
                    $list_id = $irow['id'];
                    $first = true;

                    $ieres = sqlStatement("SELECT encounter " .
                    "FROM issue_encounter " .
                    "WHERE pid = '$patient_id' AND list_id = '$list_id' " .
                    "ORDER BY encounter");

                    if (sqlNumRows($ieres)) {
                        while ($ierow = sqlFetchArray($ieres)) {
                            do_visit_form($irow, $ierow['encounter'], $first);
                            $first = false;
                        }
                    } else {
                        echo "<br />*** Issue $list_id for pid $patient_id has no linked visits, skipped ***\n";
                    }
                }

                echo "<p class='text-success'>Done. Inserted $insert_count visit forms.</p>\n";
                echo "</body></html>\n";
                $upgradeLock->release();
                exit();
            }
