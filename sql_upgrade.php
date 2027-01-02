<?php

/**
 * sql_upgrade.php
 *
 * This may be run after an upgraded OpenEMR has been installed.
 * It's purpose is to upgrade the MySQL OpenEMR database as needed
 * for the new release.
 *
 * @package OpenEMR
 * @author Rod Roark <rod@sunsetsystems.com>
 * @author Brady Miller <brady.g.miller@gmail.com>
 * @author Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2008-2010 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2011-2021 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @link https://github.com/openemr/openemr/tree/master
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* @TODO add language selection. needs RTL testing */

// Set these via $GLOBALS before the autoloader is available (interface/globals.php
// loads it later). The globals bag picks them up once globals.php runs.
$GLOBALS['ongoing_sql_upgrade'] = true;

$cliFromVersion = null;
$isCli = php_sapi_name() === 'cli';
if ($isCli) {
    // setting for when running as command line script
    // need this for output to be readable when running as command line
    $GLOBALS['force_simple_sql_upgrade'] = true;

    // Parse --from=VERSION and --site=NAME arguments for CLI upgrades
    $cliSite = 'default';
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--from=')) {
            $cliFromVersion ??= substr($arg, 7);
        } elseif (str_starts_with($arg, '--site=')) {
            $cliSite = substr($arg, 7);
        }
    }
    // globals.php falls back to the default site for a name it can't find,
    // so stop here rather than upgrade another site's database.
    if ($cliSite !== basename($cliSite) || str_starts_with($cliSite, '.') || !is_file(__DIR__ . '/sites/' . $cliSite . '/sqlconf.php')) {
        fwrite(STDERR, 'No site named ' . $cliSite . PHP_EOL);
        exit(1);
    }

    // Set HTTP_HOST for CLI mode so globals.php can determine the site
    // @phpstan-ignore openemr.forbiddenRequestGlobals (Required for write)
    $_SERVER['HTTP_HOST'] = $cliSite;
}

// Checks if the server's PHP version is compatible with OpenEMR:
require_once(__DIR__ . "/src/Common/Compatibility/Checker.php");
$response = OpenEMR\Common\Compatibility\Checker::checkPhpVersion();
if ($response !== true) {
    if ($isCli) {
        fwrite(STDERR, $response . "\n");
        exit(1);
    }
    die(htmlspecialchars($response));
}

@ini_set('zlib.output_compression', 0);
@ini_set('implicit_flush', 1);
@ob_end_clean();
// Disable PHP timeout.  This will not work in safe mode.
@ini_set('max_execution_time', '0');
// Decouple the upgrade continuation from browser connection state --
// prevents a client disconnect (tab close, network glitch, or a false-
// positive fallback trip in the polling loop that scares the user into
// closing the tab) from aborting the sql_upgrade script mid-flight,
// which could leave the schema in an inconsistent partial-upgrade state.
ignore_user_abort(true);
if (ob_get_level() === 0) {
    ob_start();
}

$ignoreAuth = true; // no login required
$sessionAllowWrite = true;
$GLOBALS['connection_pooling_off'] = true; // force off database connection pooling
$skipAuditLog = true; // disable audit logging during upgrades

require_once('interface/globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\DuplicateAclMerger;
use OpenEMR\Common\Auth\UpgradeSignIn\UpgradeSignInPage;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Gacl\GaclApi;
use OpenEMR\Services\Utils\PendingUpgrades;
use OpenEMR\Services\Utils\SQLUpgradeService;
use OpenEMR\Services\Utils\SqlUpgradeStartVersion;
use OpenEMR\Services\Utils\UpgradeLock;
use OpenEMR\Services\VersionService;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpFoundation\Response;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// Capture the DB version at the start of this request. Two version-
// dependent features below use this:
//   1. The prior-version dropdown preselects the row that matches the
//      current DB state, guiding users to the right starting point and
//      reducing the "re-run on already-complete install" mistake.
//   2. The client-side version-check polling loop only fires COMPLETE
//      when the DB version differs from the initial value AND matches
//      the target -- avoids firing COMPLETE prematurely if someone runs
//      the upgrade on an install already at the target.
$initialDbHumanVersion = '';
$verRow = QueryUtils::querySingleRow("SELECT v_major, v_minor, v_patch FROM version LIMIT 1");
if (
    is_array($verRow)
    && is_string($verRow['v_major'] ?? null)
    && is_string($verRow['v_minor'] ?? null)
    && is_string($verRow['v_patch'] ?? null)
) {
    $initialDbHumanVersion = $verRow['v_major'] . '.' . $verRow['v_minor'] . '.' . $verRow['v_patch'];
}
$targetHumanVersion = '';
if (isset($v_major, $v_minor, $v_patch) && is_string($v_major) && is_string($v_minor) && is_string($v_patch)) {
    $targetHumanVersion = $v_major . '.' . $v_minor . '.' . $v_patch;
}

$versions = [];
$sqldir = "$webserver_root/sql";
$dh = opendir($sqldir);
if (!$dh) {
    if ($isCli) {
        fwrite(STDERR, "Cannot read $sqldir\n");
        exit(1);
    }
    die("Cannot read " . htmlspecialchars($sqldir));
}

while (false !== ($sfname = readdir($dh))) {
    if ($sfname[0] === '.') {
        continue;
    }

    if (preg_match('/^(\d+)_(\d+)_(\d+)-to-\d+_\d+_\d+_upgrade.sql$/', $sfname, $matches)) {
        $version = $matches[1] . '.' . $matches[2] . '.' . $matches[3];
        $versions[$version] = $sfname;
    }
}

closedir($dh);
ksort($versions);

$res2 = sqlStatement("select * from lang_languages where lang_description = ?", [OEGlobalsBag::getInstance()->getString('language_default')]);
for ($iter = 0; $row = sqlFetchArray($res2); $iter++) {
    $result2[$iter] = $row;
}

if (count($result2 ?? []) === 1) {
    $defaultLangID = $result2[0]["lang_id"];
    $defaultLangName = $result2[0]["lang_description"];
    $direction = (int)$result2[0]["lang_is_rtl"] === 1 ? 'rtl' : 'ltr';
} else {
    // default to english if any problems
    $defaultLangID = 1;
    $defaultLangName = "English";
}

SessionUtil::setSession([
    'language_choice' => $defaultLangID,
    'language_direction' => $direction ?? '',
]);

$versionService = new VersionService();
try {
    $installedVersion = $versionService->fetch();
} catch (\RuntimeException) {
    // Databases older than 4.1.2 lack the v_acl and v_realpatch columns.
    $installedVersion = null;
}
$pendingUpgrades = $installedVersion === null
    ? new PendingUpgrades(database: true, acl: true, patch: true)
    : PendingUpgrades::compare($versionService->getSoftwareVersion(), $installedVersion);
// 8.4.x records the current access-control version without merging its
// duplicate Clinicians 'write' ACLs, so those duplicates are pending work too.
$aclMerger = new DuplicateAclMerger(new GaclApi());
$aclRepairPending = $aclMerger->pending('Clinicians', 'write') !== [];
if (!$isCli && !$pendingUpgrades->any() && !$aclRepairPending) {
    (new Response(ServiceContainer::getTwig()->render(
        'core/upgrade-not-needed.html.twig',
        ['siteId' => $session->get('site_id')],
    )))->send();
    return;
}

// The command line takes --from=VERSION. A browser upgrade starts at one of
// the versions chosen from the database's record, so a form post can't replay
// or skip files.
$webStartVersions = SqlUpgradeStartVersion::choices(array_keys($versions), $initialDbHumanVersion);
$upgradePage = UpgradeSignInPage::forSession($session, $versionService->getSoftwareVersion());
$signInResponse = $upgradePage->respond(CurrentRequest::get(), $session, 'sql_upgrade.php', $webStartVersions[0] ?? $initialDbHumanVersion);
if ($signInResponse instanceof Response) {
    $signInResponse->send();
    return;
}
$postedForm = CurrentRequest::get()->request;
$postedStartVersion = $postedForm->getString('form_old_version');
$offeredPostedVersion = in_array($postedStartVersion, $webStartVersions, true) ? $postedStartVersion : null;
// Check the form's token before setupCsrfKey replaces the key that signed it.
$csrfKey = $session->get('csrf_private_key');
$formSubmitted = $postedForm->getString('form_submit') !== '';
$formAccepted = $formSubmitted
    && is_string($csrfKey) && $csrfKey !== ''
    && CsrfUtils::verifyCsrfToken($postedForm->getString('csrf_token_form'), $session, 'sqlupgrade');
$requestedStartVersion = $formAccepted ? $offeredPostedVersion : null;
// A retry, or a form returned for a stale token, keeps the start version the
// operator chose.
$selectedStartVersion = $offeredPostedVersion ?? $webStartVersions[0] ?? null;

CsrfUtils::setupCsrfKey($session);
$csrfToken = CsrfUtils::collectCsrfToken($session, 'sqlupgrade');

$form_old_version = $cliFromVersion ?? $requestedStartVersion;
// Run one upgrade at a time for the site, so a second tab, a retry, or the
// command line can't replay files the first run is still applying. While
// another run holds the lock, the signed-in administrator sees that instead
// of the form.
$upgradeLock = UpgradeLock::forSiteDatabase();
$upgradeBusy = $form_old_version !== null
    ? !$upgradeLock->acquire($isCli ? 'sql_upgrade.php command line' : 'sql_upgrade.php')
    : !$isCli && $upgradeLock->heldByAnotherRun();
if ($upgradeBusy) {
    if ($isCli) {
        (new ConsoleOutput())->getErrorOutput()->writeln(UpgradeSignInPage::BUSY_ON_COMMAND_LINE);
        exit(1);
    }
    $upgradePage->busy()->send();
    return;
}
register_shutdown_function($upgradeLock->release(...));

$sqlUpgradeService = new SQLUpgradeService();

header('Content-type: text/html; charset=utf-8');

?>
<!-- @todo Adding DOCTYPE html breaks BS width/height percentages. Why? -->
<html>
<head>
    <title>OpenEMR Database Upgrade</title>
    <?php Header::setupHeader(); ?>
    <link rel="shortcut icon" href="public/images/favicon.ico" />
    <script>
        let currentVersion;
        let processProgress = 0;
        let doPoll = 0;
        let serverPaused = 0;
        // Backup completion detection. Runs independently of the recursive
        // polling loop below. Every 15 seconds, checks whether the DB's
        // v_major.v_minor.v_patch has changed since page load AND caught up
        // to what version.php on disk says is the target. sql_upgrade.php's
        // last DB write is $versionService->update(), so a match means
        // "upgrade complete." This survives every failure mode that can
        // affect the primary termination signal (streaming chunk swallowed
        // by output buffering, poll endpoint self-noise from globals.php
        // bootstrap queries polluting the "no DB activity" signal, etc.).
        // Whichever mechanism notices completion first wins the race to
        // doPoll = 0.
        //
        // The "changed since page load" gate (INITIAL_VERSION comparison)
        // prevents COMPLETE from firing in the fringe case of someone re-
        // running the upgrade on an install already at the target version.
        // In that case the current DB version equals the target on the first
        // check; without the initial-version gate the polling display would
        // terminate before the (idempotent-no-op) upgrade script finishes.
        let versionCheckIntervalId = null;
        const VERSION_CHECK_INTERVAL_MS = 15000;
        const INITIAL_VERSION = <?php echo json_encode($initialDbHumanVersion); ?>;
        const TARGET_VERSION = <?php echo json_encode($targetHumanVersion); ?>;
        <?php echo 'const CSRF_TOKEN = ' . js_escape($csrfToken) . ';' . PHP_EOL; ?>
        // recursive long polling where ending is based
        // on global doPoll true or false.
        // added a forcePollOff parameter to avoid polling from staying on indefinitely when updating from patch.sql
        async function serverStatus(version = '', start = 0, forcePollOff = 0) {
            let updateMsg = "";
            let endMsg = "<li class='text-success bg-light'>" +
                <?php echo xlj("End watching server processes for upgrade version"); ?>  +" " + currentVersion + "</li>";
            if (version) {
                currentVersion = version;
                updateMsg = "<li class='text-light bg-success'>" +
                    <?php echo xlj("Start watching server processes for upgrade version"); ?> +" " + version + "</li>";
            }

            // start polling
            let url = "library/ajax/sql_server_status.php?poll=" + encodeURIComponent(currentVersion);
            let data = new FormData;
            data.append("csrf_token_form", CSRF_TOKEN);
            data.append("poll", currentVersion);

            let response = await fetch(url, {
                method: 'post',
                body: data
            });

            if (response.status === 502) {
                progressStatus("<li class='text-light bg-danger'> ERROR: Restarting. " + response.statusText) + "</li>";
                // connection timeout, just reconnect
                if (doPoll) {
                    await serverStatus();
                }
            } else if (response.status !== 200) {
                // show error
                progressStatus("<li class='text-light bg-danger'> ERROR: " + response.statusText) + "</li>";
                // reconnect in one second
                if (doPoll) {
                    await serverStatus();
                }
            } else {
                // await status
                let status = await response.text();
                if (status === 'Internal Server Error') {
                    let errorMsg = "<li class='text-light bg-danger'>" +
                        <?php echo xlj("Stopping activity status checks. Internal Server Error"); ?> +"</li>";
                    progressStatus(errorMsg);
                    // end polling
                    doPoll = 0;
                }
                if (status === 'Authentication Error') {
                    let errorMsg = "<li class='text-light bg-danger'>" +
                        <?php echo xlj("Stopping status checks. Csrf Error. No harm to upgrade and will continue."); ?> +"</li>";
                    progressStatus(errorMsg);
                    // end polling
                    doPoll = 0;
                }
                if (version) {
                    progressStatus(updateMsg);
                }
                if (start === 1) {
                    doPoll = 1;
                    startVersionCheckIfNotRunning();
                }
                if (forcePollOff === 1) {
                    doPoll = 0;
                }
                // display to screen div
                if (status > "") {
                    progressStatus(status);
                }

                // and so forth.
                if (doPoll) {
                    await serverStatus();
                } else {
                    stopVersionCheck();
                    progressStatus(endMsg);
                }
            }
        }

        // Independent completion detection -- polls a lightweight endpoint
        // every VERSION_CHECK_INTERVAL_MS to see if the DB's v_database
        // has caught up to what version.php on disk says is the target.
        // Runs alongside serverStatus() polling; whichever notices
        // completion first drops doPoll = 0 and ends the loop.
        function startVersionCheckIfNotRunning() {
            if (versionCheckIntervalId !== null) {
                return;
            }
            versionCheckIntervalId = setInterval(async () => {
                if (!doPoll) {
                    stopVersionCheck();
                    return;
                }
                try {
                    let data = new FormData;
                    data.append("csrf_token_form", CSRF_TOKEN);
                    let resp = await fetch('library/ajax/sql_upgrade_version_check.php', {
                        method: 'post',
                        body: data
                    });
                    if (resp.status === 200) {
                        let currentVersion = (await resp.text()).trim();
                        if (currentVersion !== ''
                                && currentVersion !== INITIAL_VERSION
                                && currentVersion === TARGET_VERSION) {
                            doPoll = 0;
                            // Note -- serverStatus()'s next iteration checks
                            // doPoll and takes the else branch, calling
                            // stopVersionCheck() + rendering endMsg. No need
                            // to render here.
                        }
                    }
                } catch (e) {
                    // Network hiccup or similar -- try again next interval.
                }
            }, VERSION_CHECK_INTERVAL_MS);
        }

        function stopVersionCheck() {
            if (versionCheckIntervalId !== null) {
                clearInterval(versionCheckIntervalId);
                versionCheckIntervalId = null;
            }
        }

        /*
        * Focus scrolls to bottom of view
        * */
        function doScrolls() {
            let serverStatus = document.getElementById("serverStatus");
            let isServerBottom = serverStatus.scrollHeight - serverStatus.clientHeight <= serverStatus.scrollTop + 1;
            let processDetails = document.getElementById("processDetails");
            let isDetailsBottom = processDetails.scrollHeight - processDetails.clientHeight <= processDetails.scrollTop + 1;

            if (!isServerBottom) {
                serverStatus.scrollTop = serverStatus.scrollHeight - serverStatus.clientHeight;
            }
            if (!isDetailsBottom) {
                processDetails.scrollTop = processDetails.scrollHeight - processDetails.clientHeight;
            }
        }

        function progressStatus(msg = '') {
            let eventList = document.getElementById('status-message');
            let progressEl = document.getElementById('progress');

            if (currentVersion == "UUID") {
                if (processProgress < 30) {
                    processProgress++;
                } else if (processProgress < 40) {
                    if (Math.random() > 0.9) {
                        processProgress++;
                    }
                } else if (processProgress < 50) {
                    if (Math.random() > 0.95) {
                        processProgress++;
                    }
                } else if (processProgress < 60) {
                    if (Math.random() > 0.97) {
                        processProgress++;
                    }
                } else if (processProgress < 70) {
                    if (Math.random() > 0.98) {
                        processProgress++;
                    }
                } else if (processProgress < 80) {
                    if (Math.random() > 0.99) {
                        processProgress++;
                    }
                } else if (processProgress < 96) {
                    if (Math.random() > 0.999) {
                        processProgress++;
                    }
                } else if (processProgress < 99) {
                    if (Math.random() > 0.9999) {
                        processProgress++;
                    }
                }
                progressEl.style.width = processProgress + "%";
                progressEl.innerHTML = processProgress + "%" + " UUID Update";
            } else {
                progressEl.style.width = processProgress + "%";
                progressEl.innerHTML = processProgress + "%" + " v" + currentVersion;
            }
            if (msg) {
                eventList.innerHTML += msg;
                doScrolls();
            }
        }

        function setWarnings(othis) {
            if (othis.value < '5.0.0') {
                document.querySelector('.version-warning').classList.remove("d-none");
            } else {
                document.querySelector('.version-warning').classList.add("d-none");
            }
        }

        function pausePoll(othis) {
            if (serverPaused === 0 && doPoll === 1) {
                let alertMsg = "<li class='text-dark bg-warning'>" +
                    <?php echo xlj("Paused status checks."); ?> +"</li>";
                progressStatus(alertMsg);
                serverPaused = 1;
                doPoll = 0;
                document.querySelector('.pause-server').classList.remove("btn-success");
                document.querySelector('.pause-server').classList.add("btn-warning");
            } else if (serverPaused === 1) {
                let alertMsg = "<li class='text-dark bg-success'>" +
                    <?php echo xlj("Resuming status checks."); ?> +"</li>";
                progressStatus(alertMsg);
                serverPaused = 0;
                doPoll = 1;
                serverStatus('', 1);
                document.querySelector('.pause-server').classList.remove("btn-warning");
                document.querySelector('.pause-server').classList.add("btn-success");
            }
        }
    </script>
</head>
<body>
    <div class="container-fluid my-3">
        <div class="text-center">
            <div class="row">
                <div class="col-12">
                    <h2><?php echo xlt("OpenEMR Database Upgrade"); ?></h2>
                </div>
            </div>
            <div class="row">
                <div class="col-12 text-center">
                    <p><?php echo xlt("If you are unsure or were using a development version between two releases, then choose the older of possible releases."); ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-10 mx-auto">
            <form class="form-inline col-sm-6 mx-auto" method='post' action='sql_upgrade.php'>
                <?php echo '<input type="hidden" name="csrf_token_form" value="' . attr($csrfToken) . '" />' . PHP_EOL; ?>
                <div class="form-group mb-1">
                    <label><?php echo xlt("Please select the prior release you are converting from"); ?>:</label>
                    <select class='mx-3 form-control' name='form_old_version' onchange="setWarnings(this)">
                        <?php
                        // Offer only the versions the upgrade may start from.
                        foreach ($webStartVersions as $startVersion) {
                            echo '<option value="' . attr($startVersion) . '"' . ($startVersion === $selectedStartVersion ? ' selected' : '') . '>' . text($startVersion) . '</option>' . PHP_EOL;
                        }
                        ?>
                    </select>
                </div>
                <span class="alert alert-warning text-danger version-warning d-none">
                <?php echo xlt("If you are upgrading from a version below 5.0.0 to version 5.0.0 or greater, do note that this upgrade can take anywhere from several minutes to several hours (you will only see a whitescreen until it is complete; do not stop the script before it is complete or you risk corrupting your data)"); ?>.
            </span>
                <button type='submit' class='btn btn-primary btn-transmit' name='form_submit' value='Upgrade Database'>
                    <?php echo xlt("Upgrade Database"); ?>
                </button>
                <div class="btn-group">
                </div>
            </form>
            <!-- server status card -->
            <div class="card card-header">
            <span class="btn-group">
                <a class="btn btn-success pause-server fa fa-pause float-left" onclick="pausePoll(this)" title="<?php echo xla("Click to start or end sql server activity checks."); ?>"></a>
                <a class="btn btn-primary w-100" data-toggle="collapse" href="#serverStatus">
                    <?php echo xlt("Server Status"); ?><i class="fa fa-angle-down rotate-icon float-right"></i>
                </a>
            </span>
            </div>
            <div id="serverStatus" class="card card-body mb-1 mt-0 pb-2 h-25 overflow-auto collapse show">
                <div class="bg-light text-dark">
                    <ul id="status-message"></ul>
                </div>
            </div>
        </div>
        <!-- collapse place holder for upgrade processing on submit. -->
        <div class="card card-header">
            <a class="btn btn-primary" data-toggle="collapse" href="#processDetails">
                <?php echo xlt("Processing Details"); ?><i class="fas fa-angle-down rotate-icon float-right"></i>
            </a>
            <div id="progress-div" class="bg-secondary float-left">
                <div id="progress" class="mt-1 progress-bar bg-success" style="height:1.125rem;width:0;"></div>
            </div>
        </div>
        <div id='processDetails' class='card card-body pb-2 h-50 overflow-auto collapse show'>
            <div class='col-md bg-light text-dark'>
                <?php
                if ($form_old_version !== null) {
                    foreach ($versions as $version => $filename) {
                        if (strcmp($version, $form_old_version) < 0) {
                            continue;
                        }
                        // set polling version and start
                        $sqlUpgradeService->flush_echo("<script>serverStatus(" . js_escape($version) . ", 1);</script>");
                        $sqlUpgradeService->upgradeFromSqlFile($filename);
                        // end polling
                        sleep(5); // gives the streaming doPoll=0 chunk a delivery margin (client-side fallback counter picks up if it's still lost)
                        $sqlUpgradeService->flush_echo("<script>processProgress = 100;doPoll = 0;</script>");
                    }

                    if (!empty(OEGlobalsBag::getInstance()->get('ippf_specific'))) {
                        // Upgrade custom stuff for IPPF.
                        $sqlUpgradeService->upgradeFromSqlFile('ippf_upgrade.sql');
                    }

                    if ((!empty($v_realpatch)) && ($v_realpatch != "") && ($v_realpatch > 0)) {
                        // This release contains a patch file, so process it.
                        echo "<script>serverStatus('Patch', 0, 1);</script>";
                        $sqlUpgradeService->upgradeFromSqlFile('patch.sql');
                    }
                    flush();

                    echo "<br /><p class='text-success'>Updating UUIDs (this could take some time)<br />\n";
                    $sqlUpgradeService->flush_echo("<script>processProgress = 10; serverStatus('UUID', 1);</script>");
                    $updateUuidLog = UuidRegistry::populateAllMissingUuids();
                    if (!empty($updateUuidLog)) {
                        echo "Updated UUIDs: " . text($updateUuidLog) . "</p><br />\n";
                    } else {
                        echo "Did not need to update or add any new UUIDs</p><br />\n";
                    }
                    sleep(5); // gives the streaming doPoll=0 chunk a delivery margin (client-side fallback counter picks up if it's still lost)
                    $sqlUpgradeService->flush_echo("<script>processProgress = 100;doPoll = 0;</script>");

                    // A failed statement must not insert new-install defaults.
                    // A retry would see the row and keep that value.
                    if ($sqlUpgradeService->getFailureCount() === 0) {
                        echo "<p class='text-success'>" . xlt("Updating global configuration defaults") . "..." . "</p><br />\n";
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

                    if ($pendingUpgrades->acl || $aclRepairPending) {
                        echo '<p class="text-success">' . xlt('Updating Access Controls') . '...</p><br />' . PHP_EOL;
                        require('acl_upgrade.php');
                        echo '<br />' . PHP_EOL;
                    }

                    $failureCount = $sqlUpgradeService->getFailureCount();
                    $recordedVersion = $versionService->fetch();
                    // acl_upgrade.php leaves the access-control version behind when
                    // its work is unfinished, but it can't when 8.4.x already
                    // recorded the current version, so check the duplicates too.
                    $aclStillBehind = PendingUpgrades::compare($versionService->getSoftwareVersion(), $recordedVersion)->acl
                        || $aclMerger->pending('Clinicians', 'write') !== [];
                    $chainKeyMissing = false;
                    if ($failureCount > 0) {
                        // Leave the version behind so the upgrade can run again
                        // once the failed statements are fixed.
                        $outcome = '<p class="text-danger">' . xlt('Statements that failed') . ': ' . text((string) $failureCount) . '. '
                            . xlt('The database version was not updated. Fix the errors shown above, then run the upgrade again.') . '</p>';
                    } else {
                        $desiredVersion = $versionService->getSoftwareVersion()->upgradedRow($recordedVersion['v_acl']);
                        $line = $versionService->canRealPatchBeApplied($desiredVersion)
                            ? 'Updating version indicators. ' . xlt('Patch was also installed, updating version patch indicator')
                            : 'Updating version indicators';

                        $keyReady = false;
                        $retainedAnchor = false;
                        $site = '';
                        try {
                            $chainedRow = \OpenEMR\Common\Database\QueryUtils::querySingleRow(
                                "SELECT 1 AS found FROM log_comment_encrypt WHERE (chain IS NOT NULL AND chain <> '') OR version = 5 LIMIT 1",
                                [],
                                false,
                            );
                            $siteDir = $GLOBALS['OE_SITE_DIR'] ?? '';
                            $site = is_string($siteDir) ? $siteDir : '';
                            $keyReady = \OpenEMR\Common\Logging\Audit\AuditChainKey::provision(
                                $site,
                                is_array($chainedRow),
                                static function (string $sql, array $values): void {
                                    \OpenEMR\Common\Database\QueryUtils::sqlStatementThrowException($sql, $values, true);
                                },
                                static function () use (&$retainedAnchor): ?array {
                                    $row = \OpenEMR\Common\Database\QueryUtils::querySingleRow(
                                        'SELECT a.log_id, a.chain, a.mac, (SELECT e.mac FROM log_chain_epoch e ORDER BY e.epoch_no DESC LIMIT 1) AS epoch FROM log_chain_anchor a WHERE a.id = 1',
                                        [],
                                        false,
                                    );
                                    if (!is_array($row)) {
                                        return null;
                                    }
                                    $retainedAnchor = true;
                                    $anchor = [];
                                    foreach ($row as $column => $value) {
                                        if (is_string($column)) {
                                            $anchor[$column] = $value;
                                        }
                                    }

                                    return $anchor;
                                },
                            );
                        } catch (\OpenEMR\Common\Database\SqlQueryException) {
                            $keyReady = false;
                        }
                        if (!$keyReady) {
                            $chainKeyMissing = true;
                            if ($retainedAnchor && !\OpenEMR\Common\Logging\Audit\AuditChainKey::stored($site)) {
                                $outcome = '<p class="text-danger">'
                                    . xlt('The audit chain key file is missing while the database still has a chain anchor. The database version was not updated.')
                                    . ' '
                                    . xlt('Restore the audit chain key or follow the restart procedure in Documentation/audit-chain-key.md, then run the upgrade again.')
                                    . '</p>';
                            } else {
                                $outcome = '<p class="text-danger">'
                                    . xlt('The audit chain key was not stored. The database version was not updated.')
                                    . ' '
                                    . xlt('Fix the site directory, then run the upgrade again.')
                                    . '</p>';
                            }
                        } else {
                            echo "<p class='text-success'>" . $line . "...</p><br />\n";
                            $versionService->update($desiredVersion);
                            if ($aclStillBehind) {
                                $outcome = '<p class="text-danger">'
                                    . xlt('The database upgrade finished, but the access controls are still behind.')
                                    . ' '
                                    . xlt('Fix the errors shown above, then run the upgrade again.')
                                    . '</p>';
                            } else {
                                $outcome = "<p><p class='text-success'>"
                                    . xlt('Database and Access Control upgrade finished.')
                                    . '</p></p>';
                            }
                        }
                    }

                    echo $outcome . PHP_EOL . '</div></body></html>' . PHP_EOL;
                    $upgradeLock->release();
                    exit($isCli && ($failureCount > 0 || $aclStillBehind || $chainKeyMissing) ? 1 : 0);
                }
                if ($formSubmitted && !$formAccepted) {
                    echo '<p class="text-danger">' . xlt('The upgrade did not start because the form had expired. Submit it again.') . '</p>' . PHP_EOL;
                }
                ?>
            </div>
        </div>
    </div>
</body>
</html>
