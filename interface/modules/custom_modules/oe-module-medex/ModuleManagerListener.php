<?php

/**
 * MedEx Onboarding stub - Module Manager listener.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\AbstractModuleActionListener;
use OpenEMR\Modules\MedExOnboarding\Credentials;
use OpenEMR\Modules\MedExOnboarding\Schema;

class ModuleManagerListener extends AbstractModuleActionListener
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @param mixed $methodName
     * @param mixed $modId
     */
    public function moduleManagerAction($methodName, $modId, string $currentActionStatus = 'Success'): string
    {
        $method = is_string($methodName) ? $methodName : '';
        if ($method !== '' && method_exists(self::class, $method)) {
            $result = self::$method($modId, $currentActionStatus);
            return is_string($result) ? $result : $currentActionStatus;
        }
        return $currentActionStatus;
    }

    private function help_requested(mixed $modId, string $currentActionStatus): string
    {
        // The Module Manager appends its JSON status after whatever this prints, so its
        // script cannot parse the reply. Print a script instead: it clears that leftover
        // text and shows the help in a dialog (the Laminas page offers no other hook).
        $helpHtml = '';
        if (file_exists(__DIR__ . '/show_help.php')) {
            $included = include __DIR__ . '/show_help.php';
            $helpHtml = is_string($included) ? $included : '';
        }
        $helpJson = json_encode($helpHtml, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $titleJson = json_encode(xl('MedEx Onboarding'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo '<script>(function () {'
            . 'var log = document.getElementById("install_upgrade_log");'
            . 'if (log) { log.innerHTML = ""; log.style.display = "none"; }'
            . 'var html = ' . $helpJson . ';'
            . 'var title = ' . $titleJson . ';'
            . 'var host = window;'
            . 'try { if (window.top && typeof window.top.dlgopen === "function") { host = window.top; } } catch (e) {}'
            . 'if (typeof host.dlgopen === "function") {'
            . 'host.dlgopen("", "", "modal-xl", 0, "", title, { type: "alert", html: html, buttons: [{ text: "OK", close: true, style: "primary" }] });'
            . '} else if (log) { log.innerHTML = html; log.style.display = "block"; }'
            . '})();</script>';
        return $currentActionStatus;
    }

    /**
     * OpenEMR does not create the MedEx tables; this module does, only when they are missing.
     */

    /** MedEx ships in core below 8.6, so this module must do nothing there. */
    private static function openemrSupportsModule(): bool
    {
        $globals = \OpenEMR\Core\OEGlobalsBag::getInstance();
        $major = $globals->getInt('v_major');
        $minor = $globals->getInt('v_minor');
        return $major > 8 || ($major === 8 && $minor >= 6);
    }

    private function install(mixed $modId, string $currentActionStatus): string
    {
        if (!self::openemrSupportsModule()) {
            return xl('This module requires OpenEMR 8.6 or later. Your MedEx setup in this OpenEMR has not been changed.');
        }
        Schema::ensureTables();
        // Install is the natural moment to turn the module on: there is nothing
        // else to do with it, and the next click should be onboarding, not Enable.
        if (is_numeric($modId) && (int) $modId > 0) {
            \OpenEMR\Common\Database\QueryUtils::sqlStatementThrowException(
                "UPDATE `modules` SET `mod_active` = 1, `mod_ui_active` = 1 WHERE `mod_id` = ?",
                [(int) $modId],
                true
            );
        }
        self::openOnboarding();
        return $currentActionStatus;
    }

    /**
     * Same as install(): a module enabled before this release still gets its tables.
     */
    private function enable(mixed $modId, string $currentActionStatus): string
    {
        if (!self::openemrSupportsModule()) {
            return xl('This module requires OpenEMR 8.6 or later. Your MedEx setup in this OpenEMR has not been changed.');
        }
        Schema::ensureTables();
        // Nothing else is visible after enabling, so take the user straight to onboarding.
        self::openOnboarding();
        return $currentActionStatus;
    }

    /**
     * Open the onboarding page in a dialog after Install/Enable. The Module Manager
     * appends its JSON status after this output, so its script cannot parse the reply:
     * this script clears that leftover text and opens the dialog itself. Without a
     * dialog helper the page opens in a new tab.
     */
    private static function openOnboarding(): void
    {
        $url = \OpenEMR\Core\OEGlobalsBag::getInstance()->getWebRoot()
            . '/interface/modules/custom_modules/oe-module-medex/public/index.php';
        $urlJson = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $titleJson = json_encode(xl('MedEx Onboarding'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo '<script>(function () {'
            . 'var log = document.getElementById("install_upgrade_log");'
            . 'if (log) { log.innerHTML = ""; log.style.display = "none"; }'
            . 'var url = ' . $urlJson . ';'
            . 'var title = ' . $titleJson . ';'
            . 'var host = window;'
            . 'try { if (window.top && typeof window.top.dlgopen === "function") { host = window.top; } } catch (e) {}'
            . 'if (typeof host.dlgopen === "function") {'
            . 'host.dlgopen(url, "_blank", "modal-xl", 0, false, title);'
            . '} else { window.open(url, "_blank"); }'
            . '})();</script>';
    }

    /**
     * Reset in Module Manager starts over, so the next Enable begins at "Create or connect an account".
     * On an OpenEMR without built-in MedEx (nothing to go back to) the MedEx tables are removed; Enable
     * creates them again, empty. On versions that still include legacy MedEx only the saved account is
     * forgotten and the tables stay, because legacy MedEx reads them. The MedEx account itself is not touched.
     */
    private function reset_module(mixed $modId, string $currentActionStatus): string
    {
        self::startOver(true);
        return $currentActionStatus;
    }

    /**
     * Unregister starts over the same way as reset_module().
     */
    private function unregister(mixed $modId, string $currentActionStatus): string
    {
        // Unregistering must not destroy the saved connection or message
        // history: a later re-register/reinstall reconnects as before.
        self::startOver(false);
        return $currentActionStatus;
    }

    private static function startOver(bool $dropTables): void
    {
        if ($dropTables && Schema::legacyMedexRemoved()) {
            Schema::dropTables();
            return;
        }
        Credentials::forget();
    }

    public static function getModuleNamespace(): string
    {
        return 'OpenEMR\\Modules\\MedExOnboarding\\';
    }

    public static function initListenerSelf(): ModuleManagerListener
    {
        return new self();
    }
}
