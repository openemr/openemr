<?php

/**
 * Bootstrap for custom Fax SMS module.
 * Since this was our original example module,
 * I've left it basically intact from original.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2019 Stephen Nielson <stephen@nielson.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/*
 This module uses an abstract class to arbitrate and dispatch
 API calls to different vendor services for both the fax and sms type on a per-call basis.
 To add new vendors, just follow and use the existing dispatching flow
 for an existing service type and vendor service.
 */


use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Messaging\SendSmsEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentEvent;
use OpenEMR\Events\PatientReport\PatientReportEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\FaxSMS\BootstrapService;
use OpenEMR\Modules\FaxSMS\Enums\ServiceType;
use OpenEMR\Modules\FaxSMS\Events\NotificationEventListener;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// some flags
$allowFax = (OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? null);
$allowSMS = (OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null);
$allowSMSButtons = (OEGlobalsBag::getInstance()->get('oesms_send') ?? null);
$allowEmail = (OEGlobalsBag::getInstance()->get('oe_enable_email') ?? null);
$allowVoice = (OEGlobalsBag::getInstance()->get('oe_enable_voice') ?? null);

/**
 * @var \OpenEMR\Core\ModulesClassLoader $classLoader
 */
$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\FaxSMS\\', __DIR__ . DIRECTORY_SEPARATOR . 'src');

/**
 * @var EventDispatcherInterface $eventDispatcher
 * @var array                    $module
 * @global                       $eventDispatcher @see ModulesApplication::loadCustomModule
 * @global                       $module          @see ModulesApplication::loadCustomModule
 */

/**
 * @global EventDispatcherInterface $dispatcher Injected by the OpenEMR module loader;
 */
$dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();

$isUserPermissionOverride = BootstrapService::getVendorGlobal('oeenable_users_permissions') ?? false;


// Verify our module service permissions based on User Permission overrides.
// The Globals are set to the module services enabled status in module Setup.
// Be aware that the Globals are set to the service vendor identifier(int) values in the module setup.
// So not true/false booleans.
if ($isUserPermissionOverride) {
    OEGlobalsBag::getInstance()->set('oefax_enable_fax', !empty(BootstrapService::getUserPermission('', 'fax')) ? OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? null : false);
    OEGlobalsBag::getInstance()->set('oefax_enable_sms', !empty(BootstrapService::getUserPermission('', 'sms')) ? OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null : false);
    OEGlobalsBag::getInstance()->set('oe_enable_email', !empty(BootstrapService::getUserPermission('', 'email')) ? OEGlobalsBag::getInstance()->get('oe_enable_email') ?? null : false);
    OEGlobalsBag::getInstance()->set('oe_enable_voice', !empty(BootstrapService::getUserPermission('', 'voice')) ? OEGlobalsBag::getInstance()->get('oe_enable_voice') ?? null : false);
} else {
    // No user permission overrides, so just set to enabled/disabled based on module setup.
    OEGlobalsBag::getInstance()->set('oefax_enable_fax', !empty(OEGlobalsBag::getInstance()->get('oefax_enable_fax')) ? OEGlobalsBag::getInstance()->get('oefax_enable_fax') : false);
    OEGlobalsBag::getInstance()->set('oefax_enable_sms', !empty(OEGlobalsBag::getInstance()->get('oefax_enable_sms')) ? OEGlobalsBag::getInstance()->get('oefax_enable_sms') : false);
    OEGlobalsBag::getInstance()->set('oe_enable_email', !empty(OEGlobalsBag::getInstance()->get('oe_enable_email')) ? OEGlobalsBag::getInstance()->get('oe_enable_email') : false);
    OEGlobalsBag::getInstance()->set('oe_enable_voice', !empty(OEGlobalsBag::getInstance()->get('oe_enable_voice')) ? OEGlobalsBag::getInstance()->get('oe_enable_voice') : false);
}
// Set local variables for use in this bootstrap.
$allowFax = OEGlobalsBag::getInstance()->get('oefax_enable_fax');
$allowSMS = OEGlobalsBag::getInstance()->get('oefax_enable_sms');
$allowEmail = OEGlobalsBag::getInstance()->get('oe_enable_email');
$allowVoice = OEGlobalsBag::getInstance()->get('oe_enable_voice');

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// Core's Services menu and message inbox link to this module only through these events.
BootstrapService::subscribeMessagingLinks(
    $dispatcher,
    OEGlobalsBag::getInstance()->getWebRoot() . '/interface/modules/custom_modules/oe-module-faxsms',
    ServiceType::fromValue($allowFax) !== ServiceType::DISABLED,
    ServiceType::fromValue($allowSMS) !== ServiceType::DISABLED,
    $session,
);

if ($allowVoice) {
    $voiceVendorId = is_numeric($allowVoice) ? (int)$allowVoice : 0;
    if (ServiceType::tryFrom($voiceVendorId) !== ServiceType::VOICE) {
        ServiceContainer::getLogger()->error(
            "FaxSMS: unknown voice vendor ID '" . var_export($allowVoice, true) . "'. "
            . "Voice features disabled. To fix, run: "
            . "UPDATE globals SET gl_value = '9' WHERE gl_name = 'oe_enable_voice';"
        );
        $allowVoice = false;
        OEGlobalsBag::getInstance()->set('oe_enable_voice', false);
    }
}

function getTwigNamespaces(): array
{
    return [
        'oe-module-faxsms' => __DIR__ . '/templates',
    ];
}

// Add menu items
function oe_module_faxsms_add_menu_item(MenuEvent $event): MenuEvent
{
    $session = SessionWrapperFactory::getInstance()->getActiveSession();

    $allowFax = (OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? null);
    $allowSMS = (OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null);
    $allowEmail = (OEGlobalsBag::getInstance()->get('oe_enable_email') ?? null);

    $smsEnum = ServiceType::fromValue($allowSMS);
    $sms_label = $smsEnum->getSmsMenuLabel();
    $faxEnum = ServiceType::fromValue($allowFax);
    $fax_label = $faxEnum->getFaxMenuLabel();

    $menu = $event->getMenu();
    // Our SMS menu
    $menuItem = new stdClass();
    $menuItem->requirement = 0;
    $menuItem->target = 'sms';
    $menuItem->menu_id = 'mod0';
    $menuItem->label = $sms_label;
    $menuItem->url = "/interface/modules/custom_modules/oe-module-faxsms/messageUI.php?type=sms";
    $menuItem->children = [];
    $menuItem->acl_req = ["patients", "demo"];
    $menuItem->global_req = ["oefax_enable_sms"];
    // Our Email menu
    $menuItemEmail = new stdClass();
    $menuItemEmail->requirement = 0;
    $menuItemEmail->target = 'email';
    $menuItemEmail->menu_id = 'email';
    $menuItemEmail->label = xl("Clinic Email");
    $menuItemEmail->url = "/interface/modules/custom_modules/oe-module-faxsms/messageUI.php?type=email";
    $menuItemEmail->children = [];
    $menuItemEmail->acl_req = ["patients", "demo"];
    $menuItemEmail->global_req = ["oe_enable_email"];
    // Our FAX menu
    $menuItem2 = new stdClass();
    $menuItem2->requirement = 0;
    $menuItem2->target = 'fax';
    $menuItem2->menu_id = 'mod1';
    $menuItem2->label = $faxEnum->getFaxMenuLabel();
    $menuItem2->url = "/interface/modules/custom_modules/oe-module-faxsms/messageUI.php?type=fax";
    $menuItem2->children = [];
    $menuItem2->acl_req = ["patients", "demo"];
    $menuItem2->global_req = ["oefax_enable_fax"];

    // email reminders
    $menuItem3 = new stdClass();
    $menuItem3->requirement = 0;
    $menuItem3->target = 'fax';
    $menuItem3->menu_id = 'mod1';
    $menuItem3->label = xl("Test Email Reminders");
    $menuItem3->url = '/interface/modules/custom_modules/oe-module-faxsms/library/rc_sms_notification.php?' . QueryString::buildUntyped([
        'dryrun' => 1,
        'alert' => 0,
        'type' => 'email',
        'site' => $session->get('site_id'),
    ]);
    $menuItem3->children = [];
    $menuItem3->acl_req = ["patients", "demo"];
    $menuItem3->global_req = ["oe_enable_email"];

    $menuItem4 = new stdClass();
    $menuItem4->requirement = 0;
    $menuItem4->target = 'fax';
    $menuItem4->menu_id = 'mod1';
    $menuItem4->label = xl("Send Email Reminders");
    $menuItem4->url = '/interface/modules/custom_modules/oe-module-faxsms/library/rc_sms_notification.php?' . QueryString::buildUntyped([
        'alert' => 1,
        'type' => 'email',
        'site' => $session->get('site_id'),
    ]);
    $menuItem4->children = [];
    $menuItem4->acl_req = ["patients", "demo"];
    $menuItem4->global_req = ["oe_enable_email"];

    $menuItemSetup = new stdClass();
    $menuItemSetup->requirement = 0;
    $menuItemSetup->target = 'setup';
    $menuItemSetup->menu_id = 'mod2';
    $menuItemSetup->label = xl("Setup Services");
    $menuItemSetup->url = "/interface/modules/custom_modules/oe-module-faxsms/library/setup_services.php?module_config=1";
    $menuItemSetup->children = [];
    $menuItemSetup->acl_req = ["admin", "docs"];

    $subMenu = new stdClass();
    $subMenu->requirement = 0;
    $subMenu->target = 'subsrv';
    $subMenu->menu_id = 'reminders';
    $subMenu->label = xl("Notifications");
    $subMenu->children = [$menuItem3, $menuItem4];
    $subMenu->acl_req = [
        "admin",
        "demo"
    ];

    // Top level menu
    $topMenu = new stdClass();
    $topMenu->requirement = 0;
    $topMenu->target = 'serv';
    $topMenu->menu_id = 'service';
    $topMenu->label = xl("Services");
    $topMenu->children = [$subMenu];
    $topMenu->acl_req = [];

    $i = 0;
    foreach ($menu as $item) {
        if ($item->menu_id == 'modimg') {
            $menu[++$i] = $topMenu;
            $i++;
            continue;
        }
        $menu[$i] = $item;
        $i++;
    }
        // Child of Services top menu.
    foreach ($menu as $item) {
        if ($item->menu_id == 'service') {
            // ensure service is on in globals.
            if (!empty($allowSMS) || !empty($allowFax) || !empty($allowEmail)) {
                $item->children[] = $menuItemSetup;
            }
            if (!empty($allowEmail)) {
                $item->children[] = $menuItemEmail;
            }
            if (!empty($allowFax)) {
                $item->children[] = $menuItem2;
            }
            if (!empty($allowSMS)) {
                $item->children[] = $menuItem;
            }
            break;
        }
    }
    $event->setMenu($menu);

    return $event;
}

$eventDispatcher->addListener(MenuEvent::MENU_UPDATE, 'oe_module_faxsms_add_menu_item');

/* Moved globals Module setup section to module config panel. That's why it's there. */

// patient report send fax button
function oe_module_faxsms_patient_report_render_action_buttons(Event $event): void
{
    ?>
<button type="button" class="genfax btn btn-success btn-sm btn-send-msg" value="<?php echo xla('Send Fax'); ?>"><?php echo xlt('Send Fax'); ?></button><span id="waitplace"></span>
<input type='hidden' name='fax' value='0'>
<?php }

function oe_module_faxsms_patient_report_render_javascript_post_load(Event $event): void
{
    ?>
function getFaxContent() {
    top.restoreSession();
    document.report_form.fax.value = 1;
    let url = 'custom_report.php';
    let wait = '<span id="wait"><?php echo '  ' . xlt("Building Document") . ' ... '; ?><i class="fa fa-cog fa-spin fa-2x"></i></span>';
    $("#waitplace").append(wait);
    $.ajax({
    type: "POST",
    url: url,
    data: $("#report_form").serialize(),
    success: function (content) {
    document.report_form.fax.value = 0;
    let btnClose = <?php echo xlj("Cancel"); ?>;
    let title = <?php echo xlj("Send To Contact"); ?>;
    let url = top.webroot_url + '/interface/modules/custom_modules/oe-module-faxsms/contact.php?isContent=0&type=fax&file=' + encodeURIComponent(content);
    dlgopen(url, '', 'modal-sm', 775, '', title, {buttons: [{text: btnClose, close: true, style: 'secondary'}]});
    return false;
    }
    }).always(function () {
    $("#wait").remove();
    });
    return false;
}
$(".genfax").click(function() {getFaxContent();});
<?php }

// patient documents fax anchor
function oe_module_faxsms_document_render_action_anchors(Event $event): void
{
    ?>
<a class="btn btn-success btn-send-msg" href="" onclick="return doFax(event,file,mime)">
    <span><?php echo xlt('Send Fax'); ?></span>
</a>
<?php }

function oe_module_faxsms_document_render_javascript_fax_dialog(Event $event): void
{
    ?>
function doFax(e, filePath, mime='') {
    e.preventDefault();
    let btnClose = <?php echo xlj("Cancel"); ?>;
    let title = <?php echo xlj("Send To Contact"); ?>;
    let url = top.webroot_url + '/interface/modules/custom_modules/oe-module-faxsms/contact.php?isDocuments=1&type=fax&file=' +
    encodeURIComponent(filePath) + '&mime=' + encodeURIComponent(mime) + '&docid=' + encodeURIComponent(docid);
    dlgopen(url, 'faxto', 'modal-md', 'full', '', title, {
    buttons: [],
    sizeHeight: 'full',
    resolvePromiseOn: 'close'
    }).then(function () {
        top.restoreSession();
    });
    return false;
}
<?php }

function oe_module_faxsms_sms_render_action_buttons(Event $event): void
{
    ?>
<button type="button" class="sendsms btn btn-success btn-send-msg" onclick="sendSMS(<?php echo attr_js($event->getPid()); ?>, <?php echo attr_js($event->getRecipientPhone()); ?>);" value="true"><?php echo xlt('Send SMS'); ?></button>
<?php }

function oe_module_faxsms_sms_render_javascript_post_load(Event $event): void
{
    ?>
function sendSMS(pid, phone) {
    let btnClose = <?php echo xlj("Cancel"); ?>;
    let title = <?php echo xlj("Send SMS Message"); ?>;
    let url = top.webroot_url +
    '/interface/modules/custom_modules/oe-module-faxsms/contact.php?type=sms&isSMS=1&pid=' + encodeURIComponent(pid) +
    '&recipient=' + encodeURIComponent(phone);
    dlgopen(url, '', 'modal-md', 775, '', title, {
    buttons: [{text: btnClose, close: true, style: 'secondary'}],
    sizeHeight: 'full',
    });
}
<?php }

// Add our listeners.
if ($allowFax) {
    // patient report
    $eventDispatcher->addListener(PatientReportEvent::ACTIONS_RENDER_POST, 'oe_module_faxsms_patient_report_render_action_buttons');
    $eventDispatcher->addListener(PatientReportEvent::JAVASCRIPT_READY_POST, 'oe_module_faxsms_patient_report_render_javascript_post_load');
    // documents
    $eventDispatcher->addListener(PatientDocumentEvent::ACTIONS_RENDER_FAX_ANCHOR, 'oe_module_faxsms_document_render_action_anchors');
    $eventDispatcher->addListener(PatientDocumentEvent::JAVASCRIPT_READY_FAX_DIALOG, 'oe_module_faxsms_document_render_javascript_fax_dialog');
}

if ($allowSMSButtons) {
    $eventDispatcher->addListener(SendSmsEvent::ACTIONS_RENDER_SMS_POST, 'oe_module_faxsms_sms_render_action_buttons');
    $eventDispatcher->addListener(SendSmsEvent::JAVASCRIPT_READY_SMS_POST, 'oe_module_faxsms_sms_render_javascript_post_load');
}

if ((!empty($session->get('authUserID')) || !$session->get('pid')) && ($allowSMS || $allowEmail || $allowVoice)) {
    (new NotificationEventListener($eventDispatcher, OEGlobalsBag::getInstance()->getKernel()))->subscribeToEvents();
}
