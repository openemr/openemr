<?php

/**
 * Applies a release's patch.sql to a site's database.
 *
 * This may be run after an upgraded OpenEMR has been installed. Its purpose
 * is to upgrade the MySQL OpenEMR database as needed for the new release.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2008-2010 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// Checks if the server's PHP version is compatible with OpenEMR:
require_once(__DIR__ . "/src/Common/Compatibility/Checker.php");
$response = OpenEMR\Common\Compatibility\Checker::checkPhpVersion();
if ($response !== true) {
    die(htmlspecialchars($response));
}

// Disable PHP timeout.  This will not work in safe mode.
ini_set('max_execution_time', '0');

$ignoreAuth = true; // no login required

require_once('interface/globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\UpgradeSignIn\UpgradeSignInPage;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Utils\PendingUpgrades;
use OpenEMR\Services\Utils\SQLUpgradeService;
use OpenEMR\Services\Utils\UpgradeLock;
use OpenEMR\Services\VersionService;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpFoundation\Response;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
// Force logging off
OEGlobalsBag::getInstance()->set("enable_auditlog", 0);

$versionService = new VersionService();
$installedVersion = $versionService->fetch();
$pendingUpgrades = PendingUpgrades::compare($versionService->getSoftwareVersion(), $installedVersion);
// The patch records the release's schema version, so it must not run on a
// database that still needs sql_upgrade.php, which applies the patch itself.
if (!$pendingUpgrades->patch || $pendingUpgrades->database) {
    (new Response(ServiceContainer::getTwig()->render(
        'core/upgrade-not-needed.html.twig',
        ['siteId' => $session->get('site_id'), 'databaseUpgradeNeeded' => $pendingUpgrades->database],
    )))->send();
    return;
}

$upgradePage = UpgradeSignInPage::forSession($session, $versionService->getSoftwareVersion());
$request = CurrentRequest::get();
// Run one upgrade at a time for the site. While another run holds the lock,
// the signed-in administrator sees that instead of the Run button.
$upgradeLock = UpgradeLock::forSiteDatabase();
$signInResponse = $upgradePage->respond(
    $request,
    $session,
    'sql_patch.php',
    $installedVersion['v_major'] . '.' . $installedVersion['v_minor'] . '.' . $installedVersion['v_patch'],
) ?? ($upgradeLock->heldByAnotherRun() ? $upgradePage->busy() : null)
    ?? $upgradePage->confirmRun($request, $session, 'sql_patch.php', xl('Database Patch'))
    ?? ($upgradeLock->acquire('sql_patch.php') ? null : $upgradePage->busy());
if ($signInResponse instanceof Response) {
    // The sign-in and the Run button are for browsers, so on the command line
    // only the lock answers.
    if (PHP_SAPI === 'cli') {
        (new ConsoleOutput())->getErrorOutput()->writeln(UpgradeSignInPage::BUSY_ON_COMMAND_LINE);
        exit(1);
    }
    $signInResponse->send();
    return;
}
register_shutdown_function($upgradeLock->release(...));

$EMRversion = $versionService->getSoftwareVersion()->base;

$sqlUpgradeService = new SQLUpgradeService();
?>


<html>
<head>
<title>OpenEMR <?php echo attr($EMRversion) ?> <?php echo xlt('Database Patch'); ?></title>
<link rel="shortcut icon" href="public/images/favicon.ico" />
</head>
<body style="color:green;">

<div style="box-shadow: 3px 3px 5px 6px #ccc; border-radius: 20px; padding: 10px 40px;background-color:#EFEFEF; width:500px; margin:40px auto">

  <p style="font-weight:bold; font-size:1.8em; text-align:center">OpenEMR <?php echo text($EMRversion),' ',xlt('Database Patch'),' ',text($v_realpatch) ?></p>
  <p style="font-weight:bold; text-align:center;"><?php echo xlt('Applying Patch to site'),' : ',text($session->get('site_id')) ?></p>


    <?php
    $sqlUpgradeService->upgradeFromSqlFile('patch.sql');
    flush();

    echo "<br /><p class='text-success'>Updating UUIDs (this could take some time)<br />\n";
    $sqlUpgradeService->flush_echo();
    $updateUuidLog = UuidRegistry::populateAllMissingUuids();
    if (!empty($updateUuidLog)) {
        echo "Updated UUIDs: " . text($updateUuidLog) . "</p>\n";
    } else {
        echo "Did not need to update or add any new UUIDs</p>\n";
    }
    $sqlUpgradeService->flush_echo();

    if ($sqlUpgradeService->getFailureCount() === 0) {
        echo '<p style="font-weight:bold; text-align:left; color:green">',xlt('Updating global configuration defaults'),'...</p>';
        $skipGlobalEvent = true; // use in globals.inc.php script to skip event stuff
        require_once("library/globals.inc.php");
        // A site without language_default never ran the upgrade insert.
        // Store the setting off before the defaults pass stores the
        // new-install value.
        $npiRow = QueryUtils::querySingleRow(
            "SELECT gl_name FROM globals WHERE gl_name = ?",
            ['addrbook_require_npi']
        );
        if ($npiRow === false) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO globals (gl_name, gl_index, gl_value) VALUES (?, '0', '0')",
                ['addrbook_require_npi']
            );
        }
        foreach ($GLOBALS_METADATA as $grparr) {
            foreach ($grparr as $fldid => $fldarr) {
                [$fldname, $fldtype, $flddef, $flddesc] = $fldarr;
                if (is_array($fldtype) || (!str_starts_with((string) $fldtype, 'm_'))) {
                    $row = sqlQuery("SELECT count(*) AS count FROM globals WHERE gl_name = '$fldid'");
                    if (empty($row['count'])) {
                        sqlStatement("INSERT INTO globals ( gl_name, gl_index, gl_value ) " .
                        "VALUES ( '$fldid', '0', '$flddef' )");
                    }
                }
            }
        }
    }

    $failureCount = $sqlUpgradeService->getFailureCount();
    if ($failureCount > 0) {
        // Leave the patch level behind so the patch can run again once the
        // failed statements are fixed.
        $outcome = '<p class="text-danger">' . xlt('Statements that failed') . ': ' . text((string) $failureCount) . '. '
            . xlt('The database version was not updated. Fix the errors shown above, then run the patch again.') . '</p>';
    } else {
        $desiredVersion = $versionService->getSoftwareVersion()->upgradedRow($versionService->fetch()['v_acl']);
        if ($versionService->canRealPatchBeApplied($desiredVersion)) {
            echo '<p style="font-weight:bold; text-align:left;">',xlt('Updating version indicators'),'...</p>';
            $versionService->update($desiredVersion);
        }

        $outcome = '<p style="text-align:center; font-size:1.8em;">' . xlt('Database Patch') . ' ' . text((string) $desiredVersion['v_realpatch']) . ' ' . xlt('finished') . '.</p>'
            . '<p style="text-align:center; font-size:1.8em;">OpenEMR ' . xlt('Version') . ' = ' . text($EMRversion . '(' . $desiredVersion['v_realpatch'] . ')') . '.</p>';
    }

    echo $outcome;
    $upgradeLock->release();

    echo '<p><a style="border-radius: 10px; padding:5px; width:200px; margin:0 auto; background-color:green; color:white; font-weight:bold; display:block; text-align:center;" href="index.php?site=',attr($session->get('site_id')) . '">',xlt('Log in'),'</a></p>';

    if (isset($_SERVER['HTTP_REFERER'])) {
        $split = preg_split('/\//', (string) $_SERVER['HTTP_REFERER']);
        if ($split[count($split) - 1] == 'admin.php') {
            echo '<p><a style="border-radius: 10px; padding:5px; width:200px; margin:0 auto; background-color:green; color:white; font-weight:bold; display:block; text-align:center;" href="admin.php">',xlt('Back to Admin Page'),'</a></p>';
        }
    }

    ?>
</div>
</body>
</html>
<?php
// Tell a command-line caller that the patch still has to be applied.
if (PHP_SAPI === 'cli' && $failureCount > 0) {
    exit(1);
}
