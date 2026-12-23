<?php

/**
 * Injects card-lock heartbeat script, user-admin flags, and menus.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\User\UserEditRenderEvent;
use OpenEMR\Events\User\UserUpdatedEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Menu\PatientMenuEvent;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Smartcard\DbUserSecurityStore;
use OpenEMR\Modules\OpenPgp\Smartcard\UserSecurityPreferences;
use stdClass;
use Twig\Loader\FilesystemLoader;

final class SmartcardUiListener
{
    public function addScripts(ScriptFilterEvent $event): void
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        if (!$settings->isCardLockEnabled()) {
            return;
        }
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $scripts = $event->getScripts();
        $scripts[] = $webRoot . '/interface/modules/custom_modules/oe-module-openpgp/public/js/smartcard.js';
        $event->setScripts($scripts);
    }

    public function renderUserFlags(UserEditRenderEvent $event): void
    {
        if (!AclMain::aclCheckCore('admin', 'users')) {
            return;
        }
        $userId = $event->getUserId();
        $uid = is_int($userId) ? $userId : 0;
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $href = $webRoot . '/interface/modules/custom_modules/oe-module-openpgp/public/user-security.php';
        if ($uid > 0) {
            $href .= '?user_id=' . $uid;
        }
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(dirname(__DIR__, 2) . '/templates', 'openpgp');
        }
        $event->addHtml($twig->render('@openpgp/user_admin_link.html.twig', [
            'href' => $href,
        ]));
    }

    public function onUserUpdated(UserUpdatedEvent $event): void
    {
        $uidRaw = $event->getUserId();
        $userId = is_int($uidRaw) ? $uidRaw : (is_string($uidRaw) && ctype_digit($uidRaw) ? (int) $uidRaw : 0);
        if ($userId <= 0) {
            return;
        }
        $data = $event->getNewUserData();
        if (!isset($data['openpgp_user_security_present'])) {
            return;
        }
        $store = new DbUserSecurityStore();
        $current = $store->get($userId);
        $store->save(new UserSecurityPreferences(
            $userId,
            isset($data['openpgp_card_login_user']),
            isset($data['openpgp_webauthn_user']),
            isset($data['openpgp_card_lock_user']),
            isset($data['openpgp_password_only']),
            $current->lastHeartbeat,
            isset($data['openpgp_two_hop_verified']),
            $current->wotRevoked,
        ));
    }

    public function addAdminMenu(MenuEvent $event): MenuEvent
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        $menu = $event->getMenu();
        foreach ($menu as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }
            $menuId = is_string($item->menu_id ?? null) ? $item->menu_id : null;
            $label = is_string($item->label ?? null) ? $item->label : null;
            if ($menuId === 'admimg' || $label === 'Admin') {
                if (!isset($item->children) || !is_array($item->children)) {
                    $item->children = [];
                }
                $sec = new stdClass();
                $sec->requirement = 0;
                $sec->target = 'adm0';
                $sec->menu_id = 'openpgp_smartcard';
                $sec->label = xlt('OpenPGP smart card');
                $sec->url = '/interface/modules/custom_modules/oe-module-openpgp/public/smartcard-admin.php';
                $sec->children = [];
                $sec->acl_req = ['admin', 'super'];
                $item->children[] = $sec;
                if ($settings->isWotEnabled()) {
                    $wot = new stdClass();
                    $wot->requirement = 0;
                    $wot->target = 'adm0';
                    $wot->menu_id = 'openpgp_wot';
                    $wot->label = xlt('OpenPGP Web of Trust');
                    $wot->url = '/interface/modules/custom_modules/oe-module-openpgp/public/wot-admin.php';
                    $wot->children = [];
                    $wot->acl_req = ['admin', 'super'];
                    $item->children[] = $wot;
                }
                break;
            }
        }
        $event->setMenu($menu);
        return $event;
    }

    public function addPatientMenu(PatientMenuEvent $event): PatientMenuEvent
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        if (!$settings->isSensitiveNotesEffectivelyEnabled()) {
            return $event;
        }
        $menu = $event->getMenu();
        $item = new stdClass();
        $item->label = xlt('Sensitive note');
        $item->url = OEGlobalsBag::getInstance()->getWebRoot()
            . '/interface/modules/custom_modules/oe-module-openpgp/public/sensitive-note.php';
        $item->menu_id = 'openpgp_sensitive_note';
        $item->target = 'mod';
        $item->acl_req = ['patients', 'notes'];
        $menu[] = $item;
        $event->setMenu($menu);
        return $event;
    }
}
