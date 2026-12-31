<?php

/**
 * Script for the globals editor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2010 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2016-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2020-2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2022 Discover and Change <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/globals.inc.php");

/** @var array<string,array<string,array<int,mixed>>> $GLOBALS_METADATA */
/** @var list<string> $USER_SPECIFIC_GLOBALS */
/** @var list<string> $USER_SPECIFIC_TABS */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\OeUI\OemrUI;
use OpenEMR\Services\Globals\EncryptedGlobalValue;
use OpenEMR\Services\Globals\GlobalSetting;
use OpenEMR\Services\Globals\GlobalsSaveGuard;
use OpenEMR\Services\Globals\UserSettingsService;
use Ramsey\Uuid\Uuid;

// Set up crypto object
$cryptoGen = ServiceContainer::getCrypto();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

$userMode = (array_key_exists('mode', $_GET) && $_GET['mode'] == 'user');

if (!$userMode) {
    // Check authorization.
    $thisauth = AclMain::aclCheckCore('admin', 'super');
    if (!$thisauth) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/super: Configuration", xl("Configuration"));
    }
}

function checkCreateCDB(): bool
{
    $globalsres = sqlStatement("SELECT gl_name, gl_index, gl_value FROM globals WHERE gl_name IN
  ('couchdb_host','couchdb_user','couchdb_pass','couchdb_port','couchdb_dbase','document_storage_method')");
    $options = [];
    while ($globalsrow = sqlFetchArray($globalsres)) {
        OEGlobalsBag::getInstance()->set($globalsrow['gl_name'], $globalsrow['gl_value']);
    }

    $directory_created = false;
    if (!empty(OEGlobalsBag::getInstance()->get('document_storage_method'))) {
        // /documents/temp/ folder is required for CouchDB
        if (!is_dir(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/temp/')) {
            $directory_created = mkdir(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/temp/', 0777, true);
            if (!$directory_created) {
                echo xlt("Failed to create temporary folder. CouchDB will not work.");
            }
        }

        $couch = new CouchDB();
        if (!$couch->check_connection()) {
            echo "<script>alert(" . xlj("CouchDB Connection Failed.") . ");</script>";
            return false;
        }

        if (OEGlobalsBag::getInstance()->getString('couchdb_host') || OEGlobalsBag::getInstance()->getString('couchdb_port') || OEGlobalsBag::getInstance()->getString('couchdb_dbase')) {
            $couch->createDB();
        }
    }

    return true;
}

/**
 * Update background_services table for a specific service following globals save.
 *
 * @author EMR Direct
 */
function updateBackgroundService($name, $active, $interval)
{
    // order important here: next_run change dependent on _old_ value of execute_interval so it comes first
    $sql = 'UPDATE background_services SET active=?, '
        . 'next_run = next_run + INTERVAL (? - execute_interval) MINUTE, execute_interval=? WHERE name=?';
    return sqlStatement($sql, [$active, $interval, $interval, $name]);
}

/**
 * Make any necessary changes to background_services table when globals are saved.
 * To prevent an unexpected service call during startup or shutdown, follow these rules:
 * 1. Any "startup" operations should occur _before_ the updateBackgroundService() call.
 * 2. Any "shutdown" operations should occur _after_ the updateBackgroundService() call. If these operations
 * would cause errors in a running service call, it would be best to make the shutdown function itself is
 * a background service that is activated here, does nothing if active=1 or running=1 for the
 * parent service.  Then it deactivates itself by setting active=0 when it is done shutting the parent service
 * down. This will prevent non-responsiveness to the user by waiting for a service to finish.
 * 3. If any "previous" values for globals are required for startup/shutdown logic, they need to be
 * copied to a temp variable before the while($globalsrow...) loop.
 *
 * @author EMR Direct
 */
function checkBackgroundServices(): void
{
    // load up any necessary globals
    $bgservices = sqlStatement(
        "SELECT gl_name, gl_index, gl_value FROM globals WHERE gl_name IN
        (
            'phimail_enable',
            'phimail_interval',
            'auto_sftp_claims_to_x12_partner',
            'weno_rx_enable'
        )"
    );
    while ($globalsrow = sqlFetchArray($bgservices)) {
        OEGlobalsBag::getInstance()->set($globalsrow['gl_name'], $globalsrow['gl_value']);
    }

    // Set up phimail service
    $phimail_active = !OEGlobalsBag::getInstance()->getBoolean('phimail_enable') ? '0' : '1';
    $phimail_interval = max(0, OEGlobalsBag::getInstance()->getInt('phimail_interval'));
    updateBackgroundService('phimail', $phimail_active, $phimail_interval);

    // When auto SFTP is enabled in globals, set up background task to run every minute
    // to check for claims in the 'waiting' status.
    // See library/billing_sftp_service.php for the entry point to this service.
    // It is very lightweight if there is no work to do, so running every minute should
    // be OK to provider users with the best experience.
    $auto_sftp_x12 = !OEGlobalsBag::getInstance()->getBoolean('auto_sftp_claims_to_x12_partner') ? '0' : '1';
    updateBackgroundService('X12_SFTP', $auto_sftp_x12, 1);

    /**
     * Setup background services for Weno when it is enabled
     * this is to sync the prescription logs.
     * weno_rx_enable keeps its value when the module is disabled in Module
     * Manager, so the module state must agree too. Otherwise saving globals
     * would restart services whose module code is not loaded.
     * This matches the module's own rule (ModuleService::setModuleState()):
     * the services run only when mod_active = 1 and mod_ui_active = 0, i.e.
     * enabled and configured. mod_ui_active = 1 means installed, disabled, or
     * enabled with setup incomplete.
     */
    $wenoModule = QueryUtils::querySingleRow(
        "SELECT `mod_active`, `mod_ui_active` FROM `modules` WHERE `mod_directory` = ?",
        ['oe-module-weno']
    );
    $wenoReady = is_array($wenoModule)
        && ($wenoModule['mod_active'] ?? 0) == 1
        && ($wenoModule['mod_ui_active'] ?? 1) == 0;
    $wenoservices = ($wenoReady && OEGlobalsBag::getInstance()->getBoolean('weno_rx_enable')) ? '1' : '0';
    updateBackgroundService('WenoExchange', $wenoservices, 60);
    updateBackgroundService('WenoExchangePharmacies', $wenoservices, 1440);
}

?>
<!DOCTYPE html>
<html>
<head>
    <?php
    $saveHandled = false;

    // If we are saving user_specific globals.
    //
    if (array_key_exists('form_save', $_POST) && $_POST['form_save'] && $userMode) {
        $saveHandled = true;
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

        $postedUserGlobals = CurrentRequest::get()->request;
        $rawUserGlobalIdMap = InputString::of($postedUserGlobals, 'global_id_map');
        $userGlobalIdMap = GlobalsSaveGuard::decodeGlobalIdMap($rawUserGlobalIdMap);
        $userTruncated = $postedUserGlobals->has('global_id_map_expected') && $userGlobalIdMap === null;
        $userHasLegacyIds = $userGlobalIdMap === null && GlobalsSaveGuard::hasPostedGlobalIds($postedUserGlobals->keys());
        $i = 0;
        $userSkippedMismatches = 0;
        $authUserID = $session->get('authUserID');
        foreach ($userTruncated ? [] : $GLOBALS_METADATA as $grpname => $grparr) {
            if (in_array($grpname, $USER_SPECIFIC_TABS)) {
                foreach ($grparr as $fldid => $fldarr) {
                    if (in_array($fldid, $USER_SPECIFIC_GLOBALS)) {
                        $postedId = $userGlobalIdMap !== null ? ($userGlobalIdMap[$i] ?? null) : InputString::of($postedUserGlobals, "global_id_$i");
                        if (!GlobalsSaveGuard::postedGlobalIdMatches((string) $fldid, $postedId, $userGlobalIdMap !== null || $userHasLegacyIds)) {
                            ++$userSkippedMismatches;
                            ++$i;
                            continue;
                        }
                        [$fldname, $fldtype, $flddef, $flddesc] = $fldarr;
                        $label = "global:" . $fldid;
                        if ($fldtype == "encrypted") {
                            $fldvalue = empty(trim((string)$_POST["form_$i"])) ? '' : $cryptoGen->encryptForDatabase(trim((string)$_POST["form_$i"]));
                        } elseif ($fldtype == "encrypted_hash") {
                            $tmpValue = trim((string)$_POST["form_$i"]);
                            if (empty($tmpValue)) {
                                $fldvalue = '';
                            } else {
                                if (!AuthHash::hashValid($tmpValue)) {
                                    // a new value has been inputted, so create the hash that will then be stored
                                    $tmpValue = (new AuthHash())->passwordHash($tmpValue);
                                }
                                $fldvalue = $cryptoGen->encryptForDatabase($tmpValue);
                            }
                        } else {
                            $fldvalue = trim($_POST["form_$i"] ?? '');
                        }
                        // An encrypted value that could not be decrypted was shown empty;
                        // leaving it empty keeps the stored value rather than clearing it.
                        $keepUndecryptable = EncryptedGlobalValue::keepStoredValue(
                            $fldtype,
                            $fldvalue,
                            CurrentRequest::get()->request->getString(EncryptedGlobalValue::undecryptableFieldName($i))
                        );
                        if (!$keepUndecryptable) {
                            UserSettingsService::setUserSetting($label, $fldvalue, $authUserID, false);
                        }
                        if (($_POST["toggle_$i"] ?? '') == "YES") {
                            UserSettingsService::removeUserSetting($label);
                        }

                        ++$i;
                    }
                }
            }
        }

        $userMismatchAlert = (!$userTruncated && $userSkippedMismatches > 0)
            ? "alert(" . xlj("Some settings were not saved because they no longer matched the form. Enter those settings again.") . ");"
            : "";
        echo "<script>" . ($userTruncated ? "alert(" . xlj("The settings were not saved because the server may have limited the number of form fields (check PHP max_input_vars; OpenEMR requires at least 3000).") . ");" : $userMismatchAlert);
        if (!$userTruncated) {
            echo "if (parent.left_nav.location) {";
            echo "  parent.left_nav.location.reload();";
            echo "  parent.Title.location.reload();";
            echo "  if(self.name=='RTop'){";
            echo "  parent.RBot.location.reload();";
            echo "  }else{";
            echo "  parent.RTop.location.reload();";
            echo "  }";
            echo "}";
        }
        echo "self.location.href='edit_globals.php?mode=user&unique=yes';</script>";
    }
    ?>

    <?php
    // If we are saving main globals.
    //
    if (array_key_exists('form_save', $_POST) && $_POST['form_save'] && !$userMode) {
        $saveHandled = true;
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

        $postedGlobals = CurrentRequest::get()->request;
        $rawGlobalIdMap = InputString::of($postedGlobals, 'global_id_map');
        $globalIdMap = GlobalsSaveGuard::decodeGlobalIdMap($rawGlobalIdMap);
        $globalsTruncated = $postedGlobals->has('global_id_map_expected') && $globalIdMap === null;
        $skippedMismatches = 0;
        $hasPostedGlobalIds = $globalIdMap === null && GlobalsSaveGuard::hasPostedGlobalIds($postedGlobals->keys());

        if (!$globalsTruncated) {
            // Aug 22, 2014: Ensoftek: For Auditable events and tamper-resistance (MU2)
            // Check the current status of Audit Logging
            $auditLogStatusFieldOld = OEGlobalsBag::getInstance()->getBoolean('enable_auditlog');
            $forceBreakglassLogStatusFieldOld = OEGlobalsBag::getInstance()->getBoolean('gbl_force_log_breakglass');

            /*
             * Compare form values with old database values.
             * Only save if values differ. Improves speed.
             */

            // Get all the globals from DB
            $old_globals = sqlGetAssoc('SELECT gl_name, gl_index, gl_value FROM `globals` ORDER BY gl_name, gl_index', [], true);
            QueryUtils::inTransaction(function () use ($GLOBALS_METADATA, $old_globals, $cryptoGen, $postedGlobals, $globalIdMap, $hasPostedGlobalIds, &$skippedMismatches): void {
                $i = 0;
                foreach ($GLOBALS_METADATA as $grparr) {
                    foreach ($grparr as $fldid => $fldarr) {
                        $postedId = $globalIdMap !== null ? ($globalIdMap[$i] ?? null) : InputString::of($postedGlobals, "global_id_$i");
                        if (!GlobalsSaveGuard::postedGlobalIdMatches((string) $fldid, $postedId, $globalIdMap !== null || $hasPostedGlobalIds)) {
                            ++$skippedMismatches;
                            ++$i;
                            continue;
                        }
                        [$fldname, $fldtype, $flddef, $flddesc] = $fldarr;
                    /* Multiple choice fields - do not compare , overwrite */
                        if (!is_array($fldtype) && str_starts_with((string)$fldtype, 'm_')) {
                            if ($postedGlobals->has("form_$i")) {
                                $fldindex = 0;

                                sqlStatement("DELETE FROM globals WHERE gl_name = ?", [$fldid]);

                                foreach ($postedGlobals->all("form_$i") as $fldvalue) {
                                    $fldvalue = trim((string)$fldvalue);
                                    sqlStatement('INSERT INTO `globals` ( gl_name, gl_index, gl_value ) VALUES ( ?,?,?)', [$fldid, $fldindex, $fldvalue]);
                                    ++$fldindex;
                                }
                            }
                        } else {
                            /* check value of single field. Don't update if the database holds the same value */
                            $fldvalue = trim($postedGlobals->getString("form_$i"));

                            if ($fldtype == 'encrypted') {
                                $fldvalue = empty(trim($fldvalue)) ? '' : $cryptoGen->encryptForDatabase($fldvalue);
                            } elseif ($fldtype == 'encrypted_hash') {
                                $tmpValue = trim($fldvalue);
                                if (empty($tmpValue)) {
                                    $fldvalue = '';
                                } else {
                                    if (!AuthHash::hashValid($tmpValue)) {
                                        // a new value has been inputted, so create the hash that will then be stored
                                        $tmpValue = (new AuthHash())->passwordHash($tmpValue);
                                    }
                                    $fldvalue = $cryptoGen->encryptForDatabase($tmpValue);
                                }
                            }

                            // An encrypted value that could not be decrypted was shown empty;
                            // leaving it empty keeps the stored value rather than clearing it.
                            $keepUndecryptable = EncryptedGlobalValue::keepStoredValue(
                                $fldtype,
                                $fldvalue,
                                $postedGlobals->getString(EncryptedGlobalValue::undecryptableFieldName($i))
                            );

                            // We rely on the fact that set of keys in globals.inc.php === set of keys in `globals` table!
                            if (
                                !$keepUndecryptable
                                &&
                                (
                                !isset($old_globals[$fldid]) // if the key not found in database - update database
                                ||
                                (isset($old_globals[$fldid]) && $old_globals[$fldid]['gl_value'] !== $fldvalue) // if the value in database is different
                                )
                            ) {
                                // special treatment for some vars
                                if ($fldid == 'first_day_week') {
                                    // update PostCalendar config as well
                                    sqlStatement("UPDATE openemr_module_vars SET pn_value = ? WHERE pn_name = 'pcFirstDayOfWeek'", [$fldvalue]);
                                }

                                // Replace old values
                                sqlStatement('DELETE FROM `globals` WHERE gl_name = ?', [$fldid]);
                                sqlStatement('INSERT INTO `globals` ( gl_name, gl_index, gl_value ) VALUES ( ?, ?, ? )', [$fldid, 0, $fldvalue]);
                            }
                        }

                        ++$i;
                    }
                }
            });

            checkCreateCDB();
            checkBackgroundServices();

        // July 1, 2014: Ensoftek: For Auditable events and tamper-resistance (MU2)
        // If Audit Logging status has changed, log it.
            $auditLogStatusNew = sqlQuery("SELECT `gl_value` FROM `globals` WHERE `gl_name` = 'enable_auditlog'");
            $auditLogStatusFieldNew = $auditLogStatusNew['gl_value'];
            if ($auditLogStatusFieldOld != $auditLogStatusFieldNew) {
                EventAuditLogger::getInstance()->auditSQLAuditTamper('enable_auditlog', $auditLogStatusFieldNew);
            }
            $forceBreakglassLogStatusNew = sqlQuery("SELECT `gl_value` FROM `globals` WHERE `gl_name` = 'gbl_force_log_breakglass'");
            $forceBreakglassLogStatusFieldNew = $forceBreakglassLogStatusNew['gl_value'];
            if ($forceBreakglassLogStatusFieldOld != $forceBreakglassLogStatusFieldNew) {
                EventAuditLogger::getInstance()->auditSQLAuditTamper('gbl_force_log_breakglass', $forceBreakglassLogStatusFieldNew);
            }
        }

        $mismatchAlert = (!$globalsTruncated && $skippedMismatches > 0)
            ? "alert(" . xlj("Some settings were not saved because they no longer matched the form. Enter those settings again.") . ");"
            : "";
        echo "<script>" . ($globalsTruncated ? "alert(" . xlj("The settings were not saved because the server may have limited the number of form fields (check PHP max_input_vars; OpenEMR requires at least 3000).") . ");" : $mismatchAlert);
        if (!$globalsTruncated) {
            echo "if (parent.left_nav.location) {";
            echo "  parent.left_nav.location.reload();";
            echo "  parent.Title.location.reload();";
            echo "  if(self.name=='RTop'){";
            echo "  parent.RBot.location.reload();";
            echo "  }else{";
            echo "  parent.RTop.location.reload();";
            echo "  }";
            echo "}";
        }
        echo "self.location.href='edit_globals.php?unique=yes';</script>";
    }

    $currentRequest = CurrentRequest::get();
    $postedRequest = $currentRequest->request;
    if (
        !$saveHandled
        && $currentRequest->isMethod('POST')
        && !$postedRequest->has('form_search')
        && GlobalsSaveGuard::isTruncatedGlobalPost(
            $postedRequest->has('global_id_map_expected'),
            InputString::of($postedRequest, 'global_id_map')
        )
    ) {
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
        $redirectUrl = $userMode ? 'edit_globals.php?mode=user&unique=yes' : 'edit_globals.php?unique=yes';
        $twig = ServiceContainer::getTwig();
        echo $twig->render('super/edit_globals_truncated_alert.html.twig', [
            'alertText' => xl('The settings were not saved because the server may have limited the number of form fields (check PHP max_input_vars; OpenEMR requires at least 3000).'),
            'redirectUrl' => $redirectUrl,
        ]);
    }

    $title = ($userMode) ? xlt("User Settings") : xlt("Configuration");
    ?>
    <title><?php echo $title; ?></title>
    <?php Header::setupHeader(['common', 'jscolor', 'multi-sorted-list-widget']); ?>

    <style>
      #oe-nav-ul.tabNav {
        display: flex;
        flex-flow: column;
        max-width: 15%;
      }

      @media (max-width: 576px) {
        #oe-nav-ul.tabNav {
          max-width: inherit;
          width: 100%;
        }

        #globals-div .tabContainer {
          width: 100%;
        }
      }

      .striped .row.form-group:nth-child(even) {
        background: var(--light);
      }
    </style>
    <?php
    $heading_title = ($userMode) ? xl("Edit User Settings") : xl("Edit Configuration");

    $arrOeUiSettings = [
        'heading_title' => $heading_title,
        'include_patient_name' => false,// use only in appropriate pages
        'expandable' => true,
        'expandable_files' => ["edit_globals_xpd"],// all file names need suffix _xpd
        'action' => "",// conceal, reveal, search, reset, link or back
        'action_title' => "",
        'action_href' => "",// only for actions - reset, link or back
        'show_help_icon' => false,
        'help_file_name' => ""
    ];
    $oemr_ui = new OemrUI($arrOeUiSettings);
    $serverConfig = new ServerConfig();
    $apiUrl = $serverConfig->getInternalBaseApiUrl();
    ?>
    <script src="<?php echo attr('edit_globals.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>" type="text/javascript"></script>
    <script>
        window.oeUI.api.setApiUrlAndCsrfToken(<?php echo js_escape($apiUrl); ?>, <?php echo js_escape(CsrfUtils::collectCsrfToken($session, 'api')); ?>);
    </script>
</head>

<body <?php if ($userMode) {
    echo 'style="min-width: 700px;"';
      } ?>>

    <div id="container_div" class="<?php echo $oemr_ui->oeContainer(); ?> mt-2">
        <div class="row">
            <div class="col-sm-12 px-0 my-2">
                <?php echo $oemr_ui->pageHeading() . "\r\n"; ?>
            </div>
        </div>
        <?php
        // A stored secret that cannot be decrypted usually means the site's encryption keys
        // changed, which is serious and reaches beyond this page. The fields below still render
        // so a value can be replaced, so say it here where it is seen on every tab, and log it.
        $encryptedStored = [];
        // Setting name => its label; the labels in the metadata are already translated.
        $encryptedTitles = [];
        foreach ($GLOBALS_METADATA as $grparr) {
            foreach ($grparr as $fldid => $fldarr) {
                $isEncrypted = ($fldarr[1] ?? null) === GlobalSetting::DATA_TYPE_ENCRYPTED || ($fldarr[1] ?? null) === GlobalSetting::DATA_TYPE_ENCRYPTED_HASH;
                if ($isEncrypted && (!$userMode || in_array($fldid, $USER_SPECIFIC_GLOBALS, true))) {
                    $encryptedStored[$fldid] = null;
                    $encryptedTitles[$fldid] = is_string($fldarr[0] ?? null) ? $fldarr[0] : $fldid;
                }
            }
        }
        if ($encryptedStored !== []) {
            $encryptedNames = array_keys($encryptedStored);
            $placeholders = implode(',', array_fill(0, count($encryptedNames), '?'));
            foreach (QueryUtils::fetchRecords("SELECT `gl_name`, `gl_value` FROM `globals` WHERE `gl_index` = 0 AND `gl_name` IN ($placeholders)", $encryptedNames) as $row) {
                if (is_string($row['gl_name'] ?? null)) {
                    $encryptedStored[$row['gl_name']] = $row['gl_value'] ?? null;
                }
            }
            if ($userMode) {
                // A user's own setting is shown in place of the global one.
                $userLabels = array_map(static fn (string $name): string => 'global:' . $name, $encryptedNames);
                foreach (QueryUtils::fetchRecords("SELECT `setting_label`, `setting_value` FROM `user_settings` WHERE `setting_user` = ? AND `setting_label` IN ($placeholders)", [$session->get('authUserID'), ...$userLabels]) as $row) {
                    if (is_string($row['setting_label'] ?? null)) {
                        $encryptedStored[substr($row['setting_label'], strlen('global:'))] = $row['setting_value'] ?? null;
                    }
                }
            }
        }
        $undecryptable = EncryptedGlobalValue::findUndecryptable($cryptoGen, $encryptedStored);
        if ($undecryptable['failed'] !== []) {
            $undecryptableCount = count($undecryptable['failed']);
            ServiceContainer::getLogger()->error('Encrypted settings cannot be decrypted in the Config editor', [
                'failed' => $undecryptableCount,
                'stored' => $undecryptable['total'],
                'settings' => $undecryptable['failed'],
                'userMode' => $userMode,
            ]);
            ?>
        <div class="row">
            <div class="col-sm-12 px-0">
                <div class="alert alert-danger" role="alert" id="undecryptable-alert">
                    <h5 class="alert-heading"><?php echo xlt('Stored encrypted settings could not be decrypted'); ?>: <?php echo text($undecryptableCount . ' / ' . $undecryptable['total']); ?></h5>
                    <?php if (EncryptedGlobalValue::keysLikelyChanged($undecryptableCount, $undecryptable['total'])) { ?>
                    <p class="font-weight-bold"><?php echo xlt('None of the stored encrypted settings can be decrypted. This points to missing or replaced encryption keys, not to a single damaged value.'); ?></p>
                    <?php } ?>
                    <p><?php echo xlt('This usually means the encryption keys of this site were changed or were not carried over during an upgrade or migration. Other encrypted data, such as encrypted documents, will then be unreadable too.'); ?></p>
                    <p><?php echo xlt('Restore the original encryption keys before entering new values. A marked setting that is left empty keeps its stored value, so it works again once the keys are restored. Enter a new value only if the original keys cannot be recovered.'); ?></p>
                    <p class="mb-0"><?php echo xlt('Affected settings'); ?>:
                        <?php echo text(implode(', ', array_map(static fn (string $name): string => $encryptedTitles[$name] ?? $name, $undecryptable['failed']))); ?></p>
                </div>
            </div>
        </div>
        <?php } ?>
        <div class="row">
            <div class="col-sm-12 px-0">
                <?php if ($userMode) { ?>
                <form method='post' name='theform' id='theform' class='form-horizontal' action='edit_globals.php?mode=user' onsubmit='return top.restoreSession()'>
                <?php } else { ?>
                    <form method='post' name='theform' id='theform' class='form-horizontal' action='edit_globals.php' onsubmit='return top.restoreSession()'>
                <?php } ?>
                        <?php $renderedGlobalIds = []; ?>
                        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" /><input type="hidden" name="global_id_map_expected" value="1" />
                        <div class="clearfix">
                            <div class="btn-group oe-margin-b-10">
                                <button type='submit' class='btn btn-primary btn-save oe-pull-toward' name='form_save' value='<?php echo xla('Save'); ?>'><?php echo xlt('Save'); ?></button>
                            </div>
                            <div class="input-group col-sm-4 oe-pull-away p-0">
                                <?php // mdsupport - Optional server based searching mechanism for large number of fields on this screen.
                                $placeholder = !$userMode ? xla('Search configuration') : xla('Search user settings');
                                ?>
                                <input name='srch_desc' id='srch_desc' class='form-control' type='text' placeholder='<?php echo $placeholder; ?>' value='<?php echo(!empty($_POST['srch_desc']) ? attr($_POST['srch_desc']) : '') ?>' />
                                <span class="input-group-append">
                            <button class="btn btn-secondary btn-search" type='submit' id='globals_form_search' name='form_search'><?php echo xlt('Search'); ?></button>
                        </span>
                            </div><!-- /input-group -->
                        </div>
                        <br />
                        <div id="globals-div">
                            <ul class="tabNav tabWidthWide sticky-top" id="oe-nav-ul">
                                <?php
                                $tabClass = ' class="current"';
                                foreach ($GLOBALS_METADATA as $grpname => $grparr) {
                                    if (!$userMode || in_array($grpname, $USER_SPECIFIC_TABS)) {
                                        $grpnameStr = is_string($grpname) ? $grpname : '';
                                        // @phpstan-ignore argument.type (legacy on-the-fly translation of dynamic value; migration tracked in #11498)
                                        $tabLabel = xlt($grpnameStr);
                                        printf('<li%s><a href="#">%s</a></li>', $tabClass, $tabLabel);
                                        $tabClass = '';
                                    }
                                }
                                ?>
                            </ul>
                            <div class="tabContainer">
                                <?php
                                $i = 0;
                                $srch_item = 0;
                                $authUserID = $session->get('authUserID');
                                foreach ($GLOBALS_METADATA as $grpname => $grparr) {
                                    if (!$userMode || in_array($grpname, $USER_SPECIFIC_TABS)) {
                                        $grpnameStr = is_string($grpname) ? $grpname : '';
                                        echo " <div class='tab w-100 h-auto" . ($i ? "" : " current") . "' style='font-size: 0.9rem'>\n";

                                        echo '<div class="striped">';
                                        $addendum = $grpname === 'Appearance' ? ' (*' . xl("need to logout/login after changing these settings") . ')' : '';
                                        // @phpstan-ignore argument.type (legacy on-the-fly translation of dynamic value; migration tracked in #11498)
                                        $tabHeading = xlt($grpnameStr);
                                        $addendumHtml = text($addendum);
                                        echo <<<HTML
                                            <div class="col-sm-12 oe-global-tab-heading">
                                                <div class="oe-pull-toward" style="font-size: 1.4rem">{$tabHeading} &nbsp;</div>
                                                <div style="margin-top: 5px">{$addendumHtml}</div>
                                            </div>
                                            HTML;
                                        echo "<div class='clearfix'></div>";
                                        if ($userMode) {
                                            echo "<div class='row'>";
                                            echo "<div class='col-sm-4'>&nbsp</div>";
                                            echo "<div class='col-sm-4 font-weight-bold'>" . xlt('User Specific Setting') . "</div>";
                                            echo "<div class='col-sm-2 font-weight-bold'>" . xlt('Default Setting') . "</div>";
                                            echo "<div class='col-sm-2 font-weight-bold'>" . xlt('Default') . "</div>";
                                            echo "</div>";
                                        }

                                        foreach ($grparr as $fldid => $fldarr) {
                                            if (!$userMode || in_array($fldid, $USER_SPECIFIC_GLOBALS)) {
                                                [$fldname, $fldtype, $flddef, $flddesc] = $fldarr;

                                                // if the setting defines field options for our global setting we grab it, otherwise we default empty
                                                $fldoptions = $fldarr[4] ?? [];

                                                // mdsupport - Check for matches
                                                $srch_cl = '';
                                                $highlight_search = false;

                                                if (!empty($_POST['srch_desc']) && (stristr(($fldname . $flddesc), (string)$_POST['srch_desc']) !== false)) {
                                                    $srch_cl = ' srch';
                                                    $srch_item++;
                                                    $highlight_search = true;
                                                }

                                                // Most parameters will have a single value, but some will be arrays.
                                                // Here we cater to both possibilities.
                                                $glres = sqlStatement("SELECT gl_index, gl_value FROM globals WHERE " .
                                                    "gl_name = ? ORDER BY gl_index", [$fldid]);
                                                $glarr = [];
                                                while ($glrow = sqlFetchArray($glres)) {
                                                    $glarr[] = $glrow;
                                                }

                                                // $fldvalue is meaningful only for the single-value cases.
                                                $fldvalue = count($glarr) ? $glarr[0]['gl_value'] : $flddef;

                                                // Collect user specific setting if mode set to user
                                                $userSetting = "";
                                                $settingDefault = "checked='checked'";
                                                $globalValue = '';
                                                $globalTitle = '';
                                                if ($userMode) {
                                                    $userSettingArray = sqlQuery("SELECT * FROM user_settings WHERE setting_user=? AND setting_label=?", [$authUserID, "global:" . $fldid]);
                                                    $userSetting = $userSettingArray['setting_value'] ?? '';
                                                    $globalValue = $fldvalue;
                                                    if (!empty($userSettingArray)) {
                                                        $fldvalue = $userSetting;
                                                        $settingDefault = "";
                                                    }
                                                }
                                                $renderedGlobalIds[$i] = (string) $fldid;
                                                if ($fldtype == GlobalSetting::DATA_TYPE_HTML_DISPLAY_SECTION) {
                                                    // if the field is an html display box we want to take over the entire real estate so we will continue from here.
                                                    include 'templates/field_html_display_section.php';
                                                    ++$i; // make sure we advance the iterator here...
                                                    continue;
                                                }

                                                if ($userMode) {
                                                    echo " <div class='row form-group" . $srch_cl . "'><div class='col-sm-4'>" . ($highlight_search ? '<mark>' : '') . text($fldname) . ($highlight_search ? '</mark>' : '') . "</div><div class='col-sm-4 oe-input' title='" . attr($flddesc) . "'>\n";
                                                } else {
                                                    echo " <div class='row form-group" . $srch_cl . "'><div class='col-sm-6'>" . ($highlight_search ? '<mark>' : '') . text($fldname) . ($highlight_search ? '</mark>' : '') . "</div><div class='col-sm-6 oe-input' title='" . attr($flddesc) . "'>\n";
                                                }

                                                if (is_array($fldtype)) {
                                                    echo "  <select class='form-control' name='form_$i' id='form_$i' data-global='" . attr($fldid) . "'>\n";
                                                    foreach ($fldtype as $key => $value) {
                                                        if ($userMode) {
                                                            if ($globalValue == $key) {
                                                                $globalTitle = $value;
                                                            }
                                                        }

                                                        echo "   <option value='" . attr($key) . "'";

                                                        // Casting value to string so the comparison will be always the same type and the only thing that will check is the value
                                                        // Tried to use === but it will fail in already existing variables
                                                        if ((string)$key == (string)$fldvalue) {
                                                            echo " selected";
                                                        }

                                                        echo ">";
                                                        echo text($value);
                                                        echo "</option>\n";
                                                    }
                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_BOOL) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue == 1 ? xlt('Checked') : xlt('Not Checked');
                                                    }
                                                    echo "  <input type='checkbox' class='checkbox' name='form_$i' id='form_$i' value='1'";
                                                    if ($fldvalue) {
                                                        echo " checked";
                                                    }
                                                    echo " />\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_NUMBER) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    echo "  <input type='text' class='form-control' name='form_$i' id='form_$i' data-global='" . attr($fldid) . "' " .
                                                        "maxlength='15' value='" . attr($fldvalue) . "' />\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_TEXT) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    echo "  <input type='text' class='form-control' name='form_$i' id='form_$i' data-global='" . attr($fldid) . "' " .
                                                        "maxlength='255' value='" . attr($fldvalue) . "' />\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_DEFAULT_RANDOM_UUID) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    if (empty($fldvalue)) {
                                                        // if empty, then create a random uuid
                                                        $uuid4 = Uuid::uuid4();
                                                        $fldvalue = $uuid4->toString();
                                                    }
                                                    echo "  <input type='text' class='form-control' name='form_$i' id='form_$i' data-global='" . attr($fldid) . "' " .
                                                        "maxlength='255' value='" . attr($fldvalue) . "' />\n";
                                                } elseif (($fldtype == GlobalSetting::DATA_TYPE_ENCRYPTED) || ($fldtype == GlobalSetting::DATA_TYPE_ENCRYPTED_HASH)) {
                                                    // A stored value that cannot be decrypted (for example after the
                                                    // site's encryption keys changed) must not stop this page from
                                                    // rendering: this page is the only place the value can be replaced.
                                                    // Show the field empty with a notice so a new value can be saved.
                                                    $fldvalueDecrypted = EncryptedGlobalValue::decryptForEdit($cryptoGen, $fldvalue);
                                                    $decryptFailed = $fldvalueDecrypted === null;
                                                    $fldvalueDecrypted ??= '';
                                                    echo "  <input type='password' class='form-control' name='form_$i' id='form_$i' " .
                                                        "maxlength='255' value='" . attr($fldvalueDecrypted) . "' />\n";
                                                    if ($decryptFailed) {
                                                        // Tells the save handler to keep the stored value if this
                                                        // field is left empty, instead of overwriting it with ''.
                                                        echo "  <input type='hidden' name='" . attr(EncryptedGlobalValue::undecryptableFieldName($i)) . "' value='1' />\n";
                                                        echo "  <small class='form-text text-danger'>" .
                                                            xlt('The stored value could not be decrypted. Enter a new value and save, or leave it empty to keep the stored value.') . "</small>\n";
                                                    }
                                                    if ($userMode) {
                                                        $globalTitle = EncryptedGlobalValue::decryptForEdit($cryptoGen, $globalValue) ?? '';
                                                    }
                                                    $fldvalueDecrypted = '';
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_PASS) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    echo "  <input type='password' class='form-control' name='form_$i' " .
                                                        "maxlength='255' value='" . attr($fldvalue) . "' />\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_LANGUAGE) {
                                                    $res = sqlStatement("SELECT * FROM lang_languages ORDER BY lang_description");
                                                    echo "  <select class='form-control' name='form_$i' id='form_$i'>\n";
                                                    while ($row = sqlFetchArray($res)) {
                                                        $langDesc = is_string($row['lang_description'] ?? null) ? $row['lang_description'] : '';
                                                        echo "   <option value='" . attr($row['lang_description']) . "'";
                                                        if ($row['lang_description'] == $fldvalue) {
                                                            echo " selected";
                                                        }

                                                        echo ">";
                                                        echo text(xl_list_label($langDesc));
                                                        echo "</option>\n";
                                                    }

                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_CODE_TYPES) {
                                                    $code_types = CodeTypeRegistry::codeTypes();
                                                    echo "  <select class='form-control' name='form_$i' id='form_$i'>\n";
                                                    foreach (array_keys($code_types) as $code_key) {
                                                        $codeLabel = is_string($code_types[$code_key]['label'] ?? null) ? $code_types[$code_key]['label'] : '';
                                                        echo "   <option value='" . attr($code_key) . "'";
                                                        if ($code_key == $fldvalue) {
                                                            echo " selected";
                                                        }

                                                        echo ">";
                                                        echo text(xl_list_label($codeLabel));
                                                        echo "</option>\n";
                                                    }

                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_MULTI_LANGUAGE_SELECT) {
                                                    $res = sqlStatement("SELECT * FROM lang_languages  ORDER BY lang_description");
                                                    echo "  <select multiple class='form-control' name='form_{$i}[]' id='form_{$i}[]' size='3'>\n";
                                                    while ($row = sqlFetchArray($res)) {
                                                        $langDesc = is_string($row['lang_description'] ?? null) ? $row['lang_description'] : '';
                                                        echo "   <option value='" . attr($row['lang_description']) . "'";
                                                        foreach ($glarr as $glrow) {
                                                            if ($glrow['gl_value'] == $row['lang_description']) {
                                                                echo " selected";
                                                                break;
                                                            }
                                                        }
                                                        echo ">";
                                                        echo text(xl_list_label($langDesc));
                                                        echo "</option>\n";
                                                    }
                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_MULTI_DASHBOARD_CARDS) {
                                                    $hiddenList = [];
                                                    $ret = sqlStatement("SELECT gl_value FROM `globals` WHERE `gl_name` = 'hide_dashboard_cards'");
                                                    while ($row = sqlFetchArray($ret)) {
                                                        $hiddenList[] = $row['gl_value'];
                                                    }
                                                    // The list of cards to hide. For now add to array new cards.
                                                    // Store raw literals; escape via attr() and translate via xlt()
                                                    // once at output below.
                                                    $res = [
                                                        ['card_abrev' => '', 'card_name' => 'None or Reset'],
                                                        ['card_abrev' => 'card_allergies', 'card_name' => 'Allergies'],
                                                        ['card_abrev' => 'card_amendments', 'card_name' => 'Amendments'],
                                                        ['card_abrev' => 'card_disclosure', 'card_name' => 'Disclosures'],
                                                        ['card_abrev' => 'card_insurance', 'card_name' => 'Insurance'],
                                                        ['card_abrev' => 'card_lab', 'card_name' => 'Labs'],
                                                        ['card_abrev' => 'card_medicalproblems', 'card_name' => 'Medical Problems'],
                                                        ['card_abrev' => 'card_medication', 'card_name' => 'Medications'],
                                                        ['card_abrev' => 'card_prescriptions', 'card_name' => 'Prescriptions'], // For now don't hide because can be disabled as feature.
                                                        ['card_abrev' => 'card_vitals', 'card_name' => 'Vitals'],
                                                        ['card_abrev' => 'card_care_team', 'card_name' => 'Care Team'],
                                                        ['card_abrev' => 'card_care_experience', 'card_name' => 'Care Experience Preferences'],
                                                        ['card_abrev' => 'card_treatment_preferences', 'card_name' => 'Treatment Intervention Preferences'],
                                                        ['card_abrev' => 'card_care_plan', 'card_name' => 'Care Plan'],
                                                        ['card_abrev' => 'card_patient_flags', 'card_name' => 'Patient Flags'],
                                                        ['card_abrev' => 'card_tasks', 'card_name' => 'Tasks'],
                                                    ];
                                                    echo "  <select multiple class='form-control' name='form_{$i}[]' id='form_{$i}[]' size='14'>\n";
                                                    foreach ($res as $row) {
                                                        echo "   <option value='" . attr($row['card_abrev']) . "'";
                                                        foreach ($glarr as $glrow) {
                                                            if ($glrow['gl_value'] == $row['card_abrev']) {
                                                                echo " selected";
                                                                break;
                                                            }
                                                        }
                                                        echo ">";
                                                        // Translate + escape once at output. Card names should always
                                                        // be translated, not gated on translate_lists. PHPStan infers
                                                        // literal-string from the array shape above.
                                                        echo xlt($row['card_name']);
                                                        echo "</option>\n";
                                                    }
                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_COLOR_CODE) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    echo "  <input type='text' class='form-control' data-jscolor='' name='form_$i' id='form_$i' " .
                                                        "maxlength='15' value='" . attr($fldvalue) . "' />" .
                                                        "<input type='button' value='" . xla('Default') . "' onclick=\"document.forms[0].form_$i.jscolor.fromString(" . attr_js($flddef) . ")\">\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_DEFAULT_VISIT_CATEGORY) {
                                                    $sql = "SELECT pc_catid, pc_catname, pc_cattype
                                                FROM openemr_postcalendar_categories
                                                WHERE pc_active = 1 ORDER BY pc_seq";
                                                    $result = sqlStatement($sql);
                                                    echo "<select class='form-control' name='form_{$i}' id='form_{$i}'>\n";
                                                    echo "<option value='_blank'>" . xlt('None{{Category}}') . "</option>";
                                                    while ($row = sqlFetchArray($result)) {
                                                        $catId = $row['pc_catid'];
                                                        $name = $row['pc_catname'];
                                                        if ($catId < 9 && $catId != "5") {
                                                            continue;
                                                        }

                                                        if ($row['pc_cattype'] == 3 && !OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')) {
                                                            continue;
                                                        }

                                                        $optionStr = '<option value="%pc_catid%"%selected%>%pc_catname%</option>';
                                                        $optionStr = str_replace("%pc_catid%", attr($catId), $optionStr);
                                                        $optionStr = str_replace("%pc_catname%", text(xl_appt_category($name)), $optionStr);
                                                        $selected = ($fldvalue == $catId) ? " selected" : "";
                                                        $optionStr = str_replace("%selected%", $selected, $optionStr);
                                                        echo $optionStr;
                                                    }
                                                    echo "</select>";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_CSS || $fldtype == GlobalSetting::DATA_TYPE_TABS_CSS) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }
                                                    $themedir = OEGlobalsBag::getInstance()->getProjectDir() . "/public/themes";
                                                    $dh = opendir($themedir);
                                                    if ($dh) {
                                                        // Collect styles
                                                        $styleArray = [];
                                                        while (false !== ($tfname = readdir($dh))) {
                                                            // Only show files that contain tabs_style_ or style_ as options
                                                            if ($fldtype == 'tabs_css') {
                                                                $patternStyle = 'tabs_style_';
                                                            } else {
                                                                // $fldtype == 'css'
                                                                $patternStyle = 'style_';
                                                            }
                                                            if (
                                                                $tfname === 'style_blue.css' ||
                                                                $tfname === 'style_pdf.css' ||
                                                                !preg_match("/^" . $patternStyle . ".*\.css$/", $tfname)
                                                            ) {
                                                                continue;
                                                            }

                                                            if ($fldtype == GlobalSetting::DATA_TYPE_TABS_CSS) {
                                                                // Drop the "tabs_style_" part and any replace any underscores with spaces
                                                                $styleDisplayName = str_replace("_", " ", substr($tfname, 11));
                                                            } else { // $fldtype == 'css'
                                                                // Drop the "style_" part and any replace any underscores with spaces
                                                                $styleDisplayName = str_replace("_", " ", substr($tfname, 6));
                                                            }
                                                            // Strip the ".css" and uppercase the first character
                                                            $styleDisplayName = ucfirst(str_replace(".css", "", $styleDisplayName));

                                                            $styleArray[$tfname] = $styleDisplayName;
                                                        }
                                                        // Alphabetize styles
                                                        asort($styleArray);
                                                        // Generate style selector
                                                        echo "<select class='form-control' name='form_$i' id='form_$i'>\n";
                                                        foreach ($styleArray as $styleKey => $styleValue) {
                                                            echo "<option value='" . attr($styleKey) . "'";
                                                            if ($styleKey == $fldvalue) {
                                                                echo " selected";
                                                            }
                                                            echo ">";
                                                            echo text($styleValue);
                                                            echo "</option>\n";
                                                        }
                                                        echo "</select>\n";
                                                    }
                                                    closedir($dh);
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_HOUR) {
                                                    if ($userMode) {
                                                        $globalTitle = $globalValue;
                                                    }

                                                    echo "  <select class='form-control' name='form_$i' id='form_$i'>\n";
                                                    for ($h = 0; $h < 24; ++$h) {
                                                        echo "<option value='$h'";
                                                        if ($h == $fldvalue) {
                                                            echo " selected";
                                                        }

                                                        echo ">";
                                                        if ($h == 0) {
                                                            echo "12 AM";
                                                        } elseif ($h < 12) {
                                                            echo "$h AM";
                                                        } elseif ($h === 12) {
                                                            echo "12 PM";
                                                        } else {
                                                            echo ($h - 12) . " PM";
                                                        }

                                                        echo "</option>\n";
                                                    }

                                                    echo "  </select>\n";
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_MULTI_SORTED_LIST_SELECTOR) {
                                                    include 'templates/field_multi_sorted_list_selector.php';
                                                } elseif ($fldtype == GlobalSetting::DATA_TYPE_ADDRESS_BOOK) {
                                                    include 'templates/globals-address-book.php';
                                                }

                                                if ($userMode) {
                                                    echo " </div>\n";
                                                    echo "<div class='col-sm-2 text-danger'>" . text($globalTitle) . "</div>\n";
                                                    echo "<div class='col-sm-2 '><input type='checkbox' value='YES' name='toggle_" . $i . "' id='toggle_" . $i . "' " . $settingDefault . "/></div>\n";
                                                    if (($fldtype == 'encrypted') || ($fldtype == 'encrypted_hash')) {
                                                        echo "<input type='hidden' id='globaldefault_" . $i . "' value='" . attr($globalTitle) . "' />\n";
                                                    } else {
                                                        echo "<input type='hidden' id='globaldefault_" . $i . "' value='" . attr($globalValue) . "' />\n";
                                                    }
                                                    echo "</div>\n";
                                                } else {
                                                    echo " </div></div>\n";
                                                }
                                                ++$i;
                                            }
                                        }

                                        echo "<div class='btn-group oe-margin-b-10'>" .
                                            "<button type='submit' class='btn btn-primary btn-save oe-pull-toward' name='form_save'" .
                                            "value='" . xla('Save') . "'>" . xlt('Save') . "</button></div>";
                                        // @phpstan-ignore argument.type (legacy on-the-fly translation of dynamic value; migration tracked in #11498)
                                        $tabFooter = xlt($grpnameStr);
                                        echo <<<HTML
                                            <div class="oe-pull-away oe-margin-t-10">
                                                {$tabFooter} &nbsp;
                                                <a href="#" class="text-dark text-decoration-none fa fa-lg fa-arrow-circle-up oe-help-redirect scroll" aria-hidden="true"></a>
                                            </div>
                                            <div class="clearfix"></div>
                                            </div>
                                            HTML;
                                        echo " </div>\n";
                                    }
                                }
                                ?>
                            </div><!--End of tabContainer div-->
                        </div><!--End of globals-div div-->
                        <?php
                        $manifestTwig = ServiceContainer::getTwig();
                        echo $manifestTwig->render('super/edit_globals_manifest_input.html.twig', [
                            'manifest' => Json::encode($renderedGlobalIds),
                        ]);
                        ?>
                    </form>
            </div>
        </div>
    </div><!--End of container div-->
    <?php $oemr_ui->oeBelowContainerDiv(); ?>
    </div>
    <?php
    $post_srch_desc = $_POST['srch_desc'] ?? '';
    if (!empty($post_srch_desc) && $srch_item == 0) {
        echo "<script>alert(" . js_escape($post_srch_desc . " - " . xl('search term was not found, please try another search')) . ");</script>";
    }
    ?>

    <script>
        $(function () {
            tabbify();
            <?php // mdsupport - Highlight search results ?>
            $('.srch div.control-label').wrapInner("<mark></mark>");
            $('.tab .row.srch :first-child').closest('.tab').each(function () {
                $('.tabNav li:nth-child(' + ($(this).index() + 1) + ') a').wrapInner("<mark></mark>");
            });
            // Use the counter ($i) to make the form user friendly for user-specific globals use
            <?php
            if ($userMode) {
                for ($j = 0; $j <= $i; $j++) { ?>
            $("#form_<?php echo $j ?>").change(function () {
                $("#toggle_<?php echo $j ?>").prop('checked', false);
            });
            $("#toggle_<?php echo $j ?>").change(function () {
                if ($('#toggle_<?php echo $j ?>').prop('checked')) {
                    var defaultGlobal = $("#globaldefault_<?php echo $j ?>").val();
                    $("#form_<?php echo $j ?>").val(defaultGlobal);
                }
            });
                    <?php
                }
            }
            ?>
            $('#srch_desc').keypress(function (event) {
                if (event.which === 13 || event.keyCode === 13) {
                    event.preventDefault();
                    $('#globals_form_search').click();
                }
            });
        });
        $('.scroll').click(function () {
            if ($(window).scrollTop() == 0) {
                alert(<?php echo xlj("Already at the top of the page"); ?>);
            } else {
                window.parent.scrollTo({
                    top: 0,
                    behavior: 'smooth',
                });
                window.scrollTo({
                    top: 0,
                    behavior: 'smooth',
                });
            }
            return false;
        });
    </script>
</body>
</html>
