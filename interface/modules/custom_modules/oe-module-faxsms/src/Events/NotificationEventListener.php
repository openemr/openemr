<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Events;

use MyMailer;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OneTimeAuth;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Main\Tabs\RenderEvent;
use OpenEMR\Events\Messaging\SendNotificationEvent;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\ClickatellSMSClient;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use OpenEMR\Modules\FaxSMS\Controller\TwilioSMSClient;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class NotificationEventListener implements EventSubscriberInterface
{
    private readonly bool $isSmsEnabled;
    private readonly bool $isEmailEnabled;
    private readonly bool $isFaxEnabled;
    private readonly bool $isVoiceEnabled;

    /**
     * @var \Twig\Environment The twig rendering environment
     */
    private $twig;

    public function __construct(private readonly EventDispatcherInterface $eventDispatcher, ?Kernel $kernel = null)
    {
        $this->isSmsEnabled = !empty(OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? 0);
        $this->isFaxEnabled = !empty(OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? 0);
        $this->isEmailEnabled = !empty(OEGlobalsBag::getInstance()->get('oe_enable_email') ?? 0);
        $this->isVoiceEnabled = !empty(OEGlobalsBag::getInstance()->get('oe_enable_voice') ?? 0);

        $kernel ??= OEGlobalsBag::getInstance()->getKernel();
        $twig = new TwigContainer($this->getTemplatePath(), $kernel);
        $twigEnv = $twig->getTwig();
        $this->twig = $twigEnv;
    }

    public function getTemplatePath(): string
    {
        return \dirname(__DIR__) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "templates" . DIRECTORY_SEPARATOR;
    }

    /**
     * @return string[]
     */
    public static function getSubscribedEvents(): array
    {
        return [
            SendNotificationEvent::SEND_NOTIFICATION_BY_SERVICE => 'onNotifyEvent',
            SendNotificationEvent::SEND_NOTIFICATION_SERVICE_ONETIME => 'onNotifyDocumentRenderOneTime',
            SendNotificationEvent::SEND_NOTIFICATION_SERVICE_UNIVERSAL_ONETIME => 'onNotifyPortalPaymentOneTime',
        ];
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener('sendNotification.send', $this->onNotifySendEvent(...));
        $this->eventDispatcher->addListener('sendNotification.service.onetime', $this->onNotifyDocumentRenderOneTime(...));
        $this->eventDispatcher->addListener('sendNotification.service.universal.onetime', $this->onNotifyUniversalOneTime(...));
        $this->eventDispatcher->addListener(SendNotificationEvent::ACTIONS_RENDER_NOTIFICATION_POST, $this->notificationButton(...));
        $this->eventDispatcher->addListener(SendNotificationEvent::JAVASCRIPT_READY_NOTIFICATION_POST, $this->notificationDialogFunction(...));
        if ($this->isVoiceEnabled) {
            $this->eventDispatcher->addListener(RenderEvent::EVENT_BODY_RENDER_NAV, $this->renderPhoneButton(...));
            $this->eventDispatcher->addListener(RenderEvent::EVENT_BODY_RENDER_POST, $this->renderPhoneWidget(...));
        }
    }

    public function renderPhoneButton()
    {
        $loginCred = $this->getRCCredentials('voice');
        if ($loginCred['appKey'] && $loginCred['appSecret'] && $loginCred['jwt'] && OEGlobalsBag::getInstance()->get('oe_enable_voice') ?? false) {
            echo '
            <button id="rc-toggle-exe" class="btn btn-outline-danger btn-sm" onclick="toggleRCWidget()">
                <span id="btn-text"><i id="rc-toggle-btn" class="fa-solid fa-phone"></i></span>
            </button>';
        }
    }

    /**
     * Inject the RingCentral Embeddable softphone into every page.
     *
     * This is the execution path for the voice feature — the server-side
     * `VoiceClient::send*` methods are stubs and are not used. The twig
     * template (`templates/phone_widget.html.twig`) loads RingCentral
     * Embeddable and runs the entire softphone client-side using the
     * credentials passed in here. See {@see VoiceClient} for full context
     * and #12230 for the open work to make this path testable.
     */
    public function renderPhoneWidget(RenderEvent $event): void
    {
        $serviceType = 'voice';
        $loginCred = $this->getRCCredentials($serviceType);
        $context = [
            'clientId' => $loginCred['appKey'],
            'clientSecret' => $loginCred['appSecret'],
            'jwt' => $loginCred['jwt'],
        ];
        // Render using Twig
        if ($loginCred['appKey'] && $loginCred['appSecret'] && $loginCred['jwt']) {
            echo $this->twig->render('phone_widget.html.twig', $context);
        }
    }

    private function getRCCredentials($serviceType = 'voice'): array
    {
        AppDispatch::setModuleType($serviceType);
        try {
            $clientApp = AppDispatch::getApiService($serviceType);
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning(
                "FaxSMS: failed to load service",
                ['type' => $serviceType, 'message' => $e->getMessage()]
            );
            return ['appKey' => '', 'appSecret' => '', 'jwt' => ''];
        }
        return $clientApp->getCredentials();
    }

    /**
     * The enabled SMS vendor's client. Only these three can send an SMS.
     */
    private static function smsClient(): RCFaxClient|TwilioSMSClient|ClickatellSMSClient
    {
        $clientApp = AppDispatch::getApiService('sms');
        if ($clientApp instanceof RCFaxClient || $clientApp instanceof TwilioSMSClient || $clientApp instanceof ClickatellSMSClient) {
            return $clientApp;
        }
        throw new \RuntimeException('No SMS service is enabled.');
    }

    /**
     * Send a onetime link to SMS and/or email.
     *
     * @param SendNotificationEvent $event
     * @return string
     * @throws \Exception
     */
    public function onNotifyDocumentRenderOneTime(SendNotificationEvent $event): string
    {
        $status = 'Starting request.' . ' ';
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $site_id = $session->get('site_id') ?: 'default';
        $pid = $event->getPid();
        $data = $event->getEventData() ?? [];
        $patient = $event->fetchPatientDetails($pid);
        $text_message = $data['text_message'] ?? xl("Click link to complete document.");
        $html_message = $data['html_message'] ?? '';
        $recipientEmail = $patient['email'];
        $recipientPhone = $patient['phone'];
        $document_id = $data['document_id'] ?? 0;
        $document_name = $data['document_name'] ?? '';
        $audit_id = $data['audit_id'];
        $sendMethod = $data['notification_method'] ?? 'sms';
        $includeSMS = ($sendMethod == 'sms' || $sendMethod == 'both') && $this->isSmsEnabled;
        $includeEmail = $sendMethod == 'email' || $sendMethod == 'both';
        $parameters = [
            'pid' => $pid,
            'redirect_link' => OEGlobalsBag::getInstance()->getWebRoot() . "/portal/patient/onsitedocuments?pid=" . urlencode($pid) .
                "&auto_render_id=" . urlencode($document_id) . "&auto_render_name=" . urlencode($document_name) .
                "&audit_render_id=" . urlencode((string) $audit_id) . "&site=" . urlencode((string) $site_id),
            'email' => '',
            'expiry_interval' => $data['expiry_interval'] ?? 'PT60M',
        ];
        $service = new OneTimeAuth();
        $oneTime = $service->createPortalOneTime($parameters);
        if (!isset($oneTime['encoded_link'])) {
            ServiceContainer::getLogger()->error("NotificationEventListener: Failed to generate encoded_link with onetime service");
            return 'Failed! Redirect link.';
        }

        $status .= "Send Method: $sendMethod\n";
        $text_message = $text_message . "\n" . $oneTime['encoded_link'];
        if (empty($html_message)) {
            $html_message = "<html><body><div class='wrapper'>" . nl2br($text_message) . "</div></body></html>";
        }

        if ($patient['hipaa_allowsms'] == 'YES' && $includeSMS) {
            $status .= "Sending SMS to " . text($recipientPhone) . ': ';
            $clientApp = self::smsClient();
            $status_api = $clientApp->sendSMS(
                is_string($recipientPhone) ? $recipientPhone : null,
                "",
                $text_message,
                '' // send from the configured SMS number
            );
            if ($status_api !== true) {
                $status .= text($status_api);
            } else {
                $status .= xlt("Message sent.");
            }
        }
        $status .= "\n";
        if (
            !empty($recipientEmail)
            && ($includeEmail)
            && ($patient['hipaa_allowemail'] == 'YES')
        ) {
            $status .= "Sending email to " . text($recipientEmail) . ': ';
            $status .= text($this->emailNotification($recipientEmail, $html_message));
        }
        $status .= "\n";
        echo(nl2br($status)); //preserve html for alert status
        return 'okay';
    }

    /**
     * Send a token for universal onetime/token.
     * Example: Payment link.
     * $data = [
     *   'pid' => $e_pid,
     *   'expiry_interval' => "P2D", // valid for 2 days.
     *   'text_message' => "Please make a payment for your appointment.",
     *   'html_message' => "",
     *   'redirect_url' => OEGlobalsBag::getInstance()->getWebRoot() . "/portal/home.php?site=" . urlencode($session->get('site_id')) . "&landOn=MakePayment",
     *   'actions' => [
     *      'enforce_onetime_use' => true,
     *      'enforce_auth_pin' => true,
     *     ]
     * ];
     * // Dispatch the event. In this case, the onetime is created and emailed to the recipient.
     * OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(new SendNotificationEvent($e_pid, $data), SendNotificationEvent::SEND_NOTIFICATION_SERVICE_UNIVERSAL_ONETIME);
     *
     * @param SendNotificationEvent $event
     * @return string
     * @throws \Exception
     */
    public function onNotifyUniversalOneTime(SendNotificationEvent $event): string
    {
        // TODO: Move Implement onNotifyUniversalOneTime() method
        $status = 'Starting request.' . ' ';
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $site_id = $session->get('site_id') ?: 'default';
        $pid = $event->getPid();
        $defaultUrl = OEGlobalsBag::getInstance()->getWebRoot() . "/portal/home.php?site=" . urlencode((string) $site_id) . "&landOn=MakePayment";
        $redirectURL = $data['redirect_url'] ?? $defaultUrl;
        $data = $event->getEventData() ?? [];
        $patient = $event->fetchPatientDetails($pid);

        $recipientEmail = $data['email'] ?? $patient['email'];
        $recipientPhone = $patient['phone'];
        $sendMethod = $event->getSendNotificationMethod();
        $includeSMS = ($sendMethod == 'sms' || $sendMethod == 'both') && $this->isSmsEnabled;
        $includeEmail = $sendMethod == 'email' || $sendMethod == 'both';
        // default actions.
        $actionDefaults = [
            'enforce_onetime_use' => false, // Enforces the onetime token to be used only once.
            'extend_portal_visit' => true, // Extends the portal visit by not forcing logout redirect.
            'enforce_auth_pin' => false, // Requires the pin to be entered.
            'max_access_count' => 0, // 0 = unlimited.
        ];
        $actions = array_merge($actionDefaults, $data['actions'] ?? []); // from event data.

        $text_message = $data['text_message'] ?? xl("Click link to run application.");
        $html_message = $data['html_message'] ?? '';

        $parameters = [
            'pid' => $pid,
            'redirect_link' => $redirectURL,
            'email' => '',
            'expiry_interval' => $data['expiry_interval'] ?? 'PT60M',
            'actions' => $actions,
        ];
        // get token.
        $service = new OneTimeAuth();
        $oneTime = $service->createPortalOneTime($parameters); // create the token.

        if (!isset($oneTime['encoded_link'])) {
            ServiceContainer::getLogger()->error("NotificationEventListener: Failed to generate encoded_link with onetime service");
            return 'Failed! Redirect link.';
        }

        $status .= "Send Method: $sendMethod\n";

        $canned = "\n\n" . xlt("PIN") . ": " . $oneTime['pin'] ?? '';
        $canned .= "\n" . xlt("Link") . ": " . $oneTime['encoded_link'];
        $canned .= "\n" . xlt("If you are not automatically redirected after clicking, please copy and then paste the link into your browser's address bar.");
        $canned .= "\n" . xlt("Thank you for your attention.");
        $text_message .= $canned;
        if (empty($html_message)) {
            $html_message = "<html><body><div class='wrapper'><p>" . nl2br($text_message) . "</p></div></body></html>";
        }

        if ($patient['hipaa_allowsms'] == 'YES' && $includeSMS) {
            $status .= "Sending SMS to " . text($recipientPhone) . ': ';
            $clientApp = self::smsClient();
            $status_api = $clientApp->sendSMS(
                is_string($recipientPhone) ? $recipientPhone : null,
                "",
                $text_message,
                '' // send from the configured SMS number
            );
            if ($status_api !== true) {
                $status .= text($status_api);
            } else {
                $status .= xlt("Message sent.");
            }
        }
        $status .= "\n";
        if (
            !empty($recipientEmail)
            && ($includeEmail)
            && ($patient['hipaa_allowemail'] == 'YES')
        ) {
            $status .= "Sending email to " . text($recipientEmail) . ': ';
            $status .= text($this->emailNotification($recipientEmail, $html_message)); // TODO use mail client
        }
        $status .= "\n";
        echo (nl2br($status)); //preserve html for alert status
        return 'okay';
    }

    /**
     * Use for SMS send and email
     *
     * @param SendNotificationEvent $event
     * @return string
     */
    public function onNotifySendEvent(SendNotificationEvent $event): string
    {
        $id = $event->getPid();
        $data = $event->getEventData() ?? [];
        $patient = $event->fetchPatientDetails($id);
        $data['recipient_phone'] ??= null;
        $recipientPhone = $data['recipient_phone'] ?: $patient['phone'];
        $status = '';

        $altContent = $data['alt_content'] ?? '';
        $message = is_string($altContent) && $altContent !== ''
            ? $altContent
            : xl("Please follow below link to complete the requested document.");

        if ($patient['hipaa_allowsms'] == 'YES') {
            $clientApp = self::smsClient();
            $status_api = $clientApp->sendSMS(
                is_string($recipientPhone) ? $recipientPhone : null,
                "",
                $message,
                '' // send from the configured SMS number
            );
            $status .= $status_api === true ? xlt("Message sent.") : text($status_api);
        }

        if (!empty($patient['email']) && ($data['include_email'] ?? false) && ($patient['hipaa_allowemail'] == 'YES')) {
            $status .= $this->emailNotification($patient['email'], $message);
        }
        return $status;
    }

    /**
     * @param $email
     * @param $body
     * @param $file
     * @return string
     */
    public function emailNotification($email, $content, $file = null): string
    {
        $send = '';
        try {
            $from_name = ($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '');
            $mail = new MyMailer(true);
            $smtpEnabled = $mail::isConfigured();
            if (!$smtpEnabled) {
                return 'Error: ' . xlt("Mail was not sent. A SMTP client is not set up in Config Notifications!.");
            }
            $isHtml = (stripos((string) $content, '<html') !== false) || (stripos((string) $content, '<body') !== false);
            $html = !$isHtml ? "<html><body><div class='wrapper'>" . nl2br((string) $content) . "</div></body></html>" : $content;
            $from_name = text($from_name);
            $from = OEGlobalsBag::getInstance()->getString("practice_return_email_path");
            $mail->addReplyTo($from, $from_name);
            $mail->setFrom($from, $from);
            $to = $email;
            $to_name = $email;
            $mail->addAddress($to, $to_name);
            $subject = xl("Your clinic asks for your attention.");
            $mail->Subject = $subject;
            $mail->msgHTML($html);
            $mail->isHTML(true);
            if (!empty($file)) {
                $mail->addAttachment($file);
            }
            $send = $mail->Send();
            $mail->smtpClose();
            if (!$send) {
                error_log("Failed to send email: " . $mail->ErrorInfo);
            }
        } catch (\Throwable $e) {
            error_log("Failed to send email: " . $e->getMessage());
        }
        return $send ? xlt("Email sent.") : xlt("Email failed to send.");
    }

    /**
     * @param SendNotificationEvent $notificationEvent
     * @return void
     */
    public function notificationButton(SendNotificationEvent $notificationEvent): void
    {
        $p_data = $notificationEvent->fetchPatientDetails($notificationEvent->getPid());
        $template = $notificationEvent->getEventData()['id'] ?? '';
        $name = $notificationEvent->getEventData()['template_name'] ?? '';
        $p_data = $p_data ?: [];
        $details = array_merge($p_data, $notificationEvent->getEventData());
        $buttonName = $notificationEvent->getEventData()['is_universal'] == 1 ? xlt('Compose New Email') : xlt('Notify');
        ?>
        <button type="button" class="sendsms float-right btn btn-link btn-send-msg"
            onclick="sendNotification(
            <?php echo attr_js($notificationEvent->getPid()); ?>,
            <?php echo attr_js($name); ?>,
            <?php echo attr_js($template); ?>,
            <?php echo attr_js(json_encode($details)); ?>
                );" value="true"><?php echo $buttonName; ?></button>
    <?php }

    /**
     * Available button to use.
     *
     * @param SendNotificationEvent $notificationEvent
     * @return void
     */
    public function universalSubmitButton(SendNotificationEvent $notificationEvent): void
    {
        $e_pid = $notificationEvent->getPid();
        $p_data = $notificationEvent->fetchPatientDetails($e_pid);
        $eData = $notificationEvent->getEventData();
        $buttonName = $eData['button_name'] ?? xlt('Submit');
        ?>
        <button type="button" class="btn btn-success btn-sm btn-send-msg" onclick="sendUniversalNotification(<?php echo attr_js($e_pid) ?>)"><?php echo $buttonName; ?></button>
    <?php }

    /**
     * @param SendNotificationEvent $event
     * @return void
     */
    public function notificationDialogFunction(SendNotificationEvent $event): void
    {
        $e = $event->getEventData();
        $baseUrl = "/interface/modules/custom_modules/oe-module-faxsms/contact.php?";
        $type = $_REQUEST['type'] ?? 'sms';
        $queryParams = [];
        $queryParams['xmitMode'] = (($this->isSmsEnabled) && ($this->isEmailEnabled)) ? 'both' : 'sms';
        $queryParams['isSMS'] = $this->isSmsEnabled;
        $queryParams['isEmail'] = $this->isEmailEnabled;
        $queryParams['isFax'] = $this->isFaxEnabled;
        if ($e['is_onetime'] ?? false) {
            $queryParams['type'] = $this->isSmsEnabled ? 'sms' : 'email';
            $queryParams[$this->isSmsEnabled ? 'isSMS' : 'isEmail'] = 1;
            $queryParams['isOnetime'] = 1;
        } elseif ($e['is_universal'] ?? false) {
            $queryParams['type'] = $this->isEmailEnabled ? 'email' : 'sms';
            $queryParams['isUniversal'] = 1;
        } else {
            $queryParams['type'] = 'sms';
            $queryParams['isSMS'] = 1;
        }
        $queryParams['pid'] = '';
        $url_part = $baseUrl . http_build_query($queryParams);
        $modal = $e['modal_size'] ?? 'modal-md';
        $modal_height = $e['modal_height'] ?? '675';
        $modal_size_height = $e['modal_size_height'] ?? '';
        ?>
        function sendNotification(pid, docName, docId, details) {
            let btnClose = <?php echo xlj("Cancel"); ?>;
            let title = <?php echo xlj("Send Message"); ?>;
            let url = top.webroot_url + '<?php echo $url_part; ?>' + encodeURIComponent(pid) + '&title=' + encodeURIComponent(docName) +
            '&template_id=' + encodeURIComponent(docId) + '&details=' + encodeURIComponent(details);
            dlgopen(url, '', '<?php echo attr($modal); ?>', '<?php echo attr($modal_height); ?>', '', title, {
            buttons: [{text: btnClose, close: true, style: 'secondary'}],
            sizeHeight: '<?php echo attr($modal_size_height); ?>',
            allowDrag: true,
            allowResize: true,
        });
        }
    <?php }
}
