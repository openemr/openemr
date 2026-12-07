<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Events\Messaging\FaxAttachmentViewEvent;
use OpenEMR\Events\Messaging\ServiceInboxEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Companion to event bootstrapping
 */
class BootstrapService
{
    public function __construct()
    {
    }

    /**
     * Supply this module's pages to core's messaging events. Core names no
     * module paths, so the Services menu and the inbox's fax attachment
     * links come from here, and only for the services enabled for the current user.
     *
     * @param string $moduleUrl The module directory's absolute path, including the web root.
     */
    public static function subscribeMessagingLinks(
        EventDispatcherInterface $dispatcher,
        string $moduleUrl,
        bool $faxEnabled,
        bool $smsEnabled,
        SessionInterface $session,
    ): void {
        $dispatcher->addListener(
            ServiceInboxEvent::EVENT_NAME,
            static function (ServiceInboxEvent $event) use ($moduleUrl, $faxEnabled, $smsEnabled): void {
                if ($faxEnabled) {
                    $event->setFaxInboxUrl($moduleUrl . '/messageUI.php?type=fax');
                }
                if ($smsEnabled) {
                    $event->setSmsInboxUrl($moduleUrl . '/messageUI.php?type=sms');
                }
            }
        );
        if (!$faxEnabled) {
            return;
        }
        $dispatcher->addListener(
            FaxAttachmentViewEvent::EVENT_NAME,
            static function (FaxAttachmentViewEvent $event) use ($moduleUrl, $session): void {
                // AppDispatch::assertCsrf() checks viewFax against the contact-form token.
                $event->setViewer($moduleUrl . '/viewFax?type=fax', [
                    'type' => 'fax',
                    'docuri' => '',
                    'pid' => '',
                    'download' => '',
                    'csrf_token_form' => CsrfUtils::collectCsrfToken($session, 'contact-form'),
                ]);
            }
        );
    }

    /**
     * Get a single vendor global value
     *
     * @param string $globalName The name of the global setting to retrieve
     * @return string|null The value of the global setting, or null if not found
     */
    public static function getVendorGlobal(string $globalName): ?string
    {
        $result = sqlQuery(
            "SELECT gl_value FROM `globals` WHERE `gl_name` = ?",
            [$globalName]
        );

        return $result['gl_value'] ?? null;
    }

    /**
     * @return array
     */
    public function getVendorGlobals(): array
    {
        $vendors['oefax_enable_sms'] = '';
        $vendors['oefax_enable_fax'] = '';
        $vendors['oesms_send'] = '';
        $vendors['oerestrict_users'] = '';
        $vendors['oe_enable_email'] = '';
        $vendors['oe_enable_voice'] = '';
        $vendors['oeenable_users_permissions'] = '';

        $gl = sqlStatementNoLog(
            "SELECT gl_name, gl_value FROM `globals` WHERE `gl_name` IN(?, ?, ?, ?, ?, ?, ?)",
            ["oefax_enable_sms", "oefax_enable_fax", "oesms_send", "oerestrict_users", 'oe_enable_email', 'oe_enable_voice', 'oeenable_users_permissions']
        );
        while ($row = sqlFetchArray($gl)) {
            $vendors[$row['gl_name']] = $row['gl_value'];
        }

        return $vendors;
    }

    /**
     * @return void
     */
    public function createVendorGlobals(): void
    {
        sqlInsert(
            "INSERT INTO `globals` (`gl_name`,`gl_value`)
                VALUES ('oefax_enable_fax', '0'),
                       ('oefax_enable_sms', '0'),
                       ('oerestrict_users', '0'),
                       ('oesms_send', '0'),
                       ('oe_enable_email', '0'),
                       ('oe_enable_voice', '0'),
                       ('oeenable_users_permissions', '0')"
        );
    }

    /**
     * @param $vendors
     * @return void
     */
    public function saveVendorGlobals($vendors): void
    {
        // Comes from a Setup form POST pass in. Only want what we want!
        // Move form names to global name. Easier to read.
        $items['oefax_enable_sms'] = $vendors['sms_vendor'] ?? '';
        $items['oefax_enable_fax'] = $vendors['fax_vendor'] ?? '';
        $items['oesms_send'] = $vendors['allow_dialog'] ?? '';
        $items['oerestrict_users'] = $vendors['restrict'] ?? '';
        $items['oe_enable_email'] = $vendors['email_vendor'] ?? '';
        $items['oe_enable_voice'] = $vendors['voice_vendor'] ?? '';
        $items['oeenable_users_permissions'] = $vendors['oeenable_users_permissions'] ?? '';
        foreach ($items as $key => $vendor) {
            sqlQuery(
                "INSERT INTO `globals` (`gl_name`,`gl_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `gl_name` = ?, `gl_value` = ?",
                [$key, $vendor, $key, $vendor]
            );
        }
    }

    /**
     * Grab all Laminas Module setup or columns values.
     *
     * @param        $modId
     * @param string $col
     * @return array
     */
    public function getModuleRegistry($modId, $col = '*'): array
    {
        $registry = [];
        $sql = "SELECT $col FROM modules WHERE mod_id = ?";
        $results = sqlQuery($sql, [$modId]);
        foreach ($results as $k => $v) {
            $registry[$k] = trim(((string)preg_replace('/\R/', '', (string)$v)));
        }

        return $registry;
    }

    /**
     * @param $items
     * @return void
     */
    public function saveModuleListenerGlobals($items): void
    {
        foreach ($items as $key => $vendor) {
            $id = sqlQuery(
                "INSERT INTO `globals` (`gl_name`,`gl_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `gl_name` = ?, `gl_value` = ?",
                [$key, $vendor, $key, $vendor]
            );
        }
    }

    /**
     * @param $settings
     * @return array|false|null
     */
    public function persistSetupSettings($settings): array|null|false
    {
        // vendor for backup of setup globals.
        $vendor = '_persisted';
        $authId = 0;
        $content = json_encode($settings);
        // id is AUTO_INCREMENT: leave it out of the insert so MySQL assigns it.
        // An existing row is matched by the unique (auth_user, vendor) key.
        $sql = "INSERT INTO `module_faxsms_credentials` (`auth_user`, `vendor`, `credentials`)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `credentials` = ?, `updated` = NOW()";

        return sqlQuery($sql, [$authId, $vendor, $content, $content]);
    }

    /**
     * Settings saved by persistSetupSettings() when the module was disabled.
     *
     * @return array<mixed>
     */
    public function fetchPersistedSetupSettings(): array
    {
        $row = QueryUtils::querySingleRow(
            "SELECT `credentials` FROM `module_faxsms_credentials` WHERE `auth_user` = ? AND `vendor` = ?",
            [0, '_persisted']
        );
        // The stored JSON is in the row's credentials column. This used to be
        // read from a global of that name, which never exists, so nothing was
        // ever restored and enable() fell back to the current globals.
        return ModuleLifecycleState::decodeSettings(is_array($row) ? ($row['credentials'] ?? null) : null);
    }

    public static function getUserPermission($user_id, $service)
    {
        if (empty($user_id)) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $user_id = $session->get('authUserID', 0);
        }
        $setting_label = "module_faxsms_{$service}_permission";
        $query = "SELECT setting_value FROM user_settings WHERE setting_user = ? AND setting_label = ?";
        $result = sqlQuery($query, [$user_id, $setting_label]);
        return $result ? $result['setting_value'] : '1';
    }

    public static function usePrimaryAccount($user_id)
    {
        if (!self::getVendorGlobal('oeenable_users_permissions') ?? null) {
            return '0';
        }
        if (empty($user_id)) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $user_id = $session->get('authUserID', 0);
        }
        $setting_label = "module_faxsms_use_primary";
        $query = "SELECT setting_value FROM user_settings WHERE setting_user = ? AND setting_label = ?";
        $result = sqlQuery($query, [$user_id, $setting_label]);
        return $result ? $result['setting_value'] : '0';
    }

    public static function getPrimaryUser()
    {
        $query = "SELECT setting_user FROM user_settings WHERE setting_label = 'module_faxsms_primary_user' AND setting_value = '1' LIMIT 1";
        $result = sqlQuery($query);
        return $result ? $result['setting_user'] : '0';
    }
}
