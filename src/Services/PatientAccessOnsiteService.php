<?php

/**
 * PatientAccessOnsiteService handles the generation of patient portal access credentials and the sending of the portal
 * email credentials message.  The code originally came from the create_portallogin.php code and was abstracted into this
 * class.
 *
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @author    Paul Simon <paul@zhservices.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Tyler Wrenn <tyler@tylerwrenn.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Stephen Waite <stephen.waite@open-emr.org
 * @copyright Copyright (c) 2011 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Tyler Wrenn <tyler@tylerwrenn.com>
 * @copyright Copyright (c) 2022 Discover and Change, Inc <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Stephen Waite <stephen.waite@open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use MyMailer;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\RandomGenUtils;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\PortalCredentialsTemplateDataFilterEvent;
use OpenEMR\Events\Patient\Summary\PortalCredentialsUpdatedEvent;
use OpenEMR\FHIR\Config\ServerConfig;
use Psr\Log\LoggerInterface;
use Twig\Environment;

class PatientAccessOnsiteService
{
    private $authUser;
    private $authProvider;

    /**
     * @var Kernel
     */
    private $kernel;

    /**
     * @var Environment
     */
    private $twig;

    private readonly LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->authUser = $session->get('authUser');
        $this->authProvider = $session->get('authProvider');
        $this->kernel = OEGlobalsBag::getInstance()->getKernel();
        $this->twig = ServiceContainer::getTwig();
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    /**
     * User settings is used extensively throughout
     * OpenEMR to persist user specific values.
     *
     * @param $label
     * @param $user
     * @return mixed|string
     */
    public static function fetchUserSetting($label, $user = null): mixed
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $sql = "SELECT setting_value FROM user_settings WHERE setting_user = ? AND setting_label = ? ORDER BY setting_user LIMIT 1";
        $user ??= $session->get('authUserID');
        $rtn = sqlQueryNoLog($sql, [$user, $label]);

        return $rtn['setting_value'] ?? 0;
    }

    /**
     * The $forced_reset_disable argument of saveCredentials() under the
     * portal_force_credential_reset global: '1' skips the password change at the first portal
     * login, '2' follows the "disable forced reset" box the user last left in the credentials
     * dialog, and anything else, including the default '0', forces the change.
     *
     * @param string   $policy The portal_force_credential_reset global.
     * @param int|null $userId The user whose dialog choice applies under '2'; null for the logged-in user.
     * @return int 1 to skip the forced password change, 0 to force it.
     */
    public static function forcedResetDisableForPolicy(string $policy, ?int $userId = null): int
    {
        if ($policy === '1') {
            return 1;
        }
        if ($policy !== '2') {
            return 0;
        }
        $dialogChoice = self::fetchUserSetting('portal_login.credential_reset_disable', $userId);
        return in_array($dialogChoice, ['1', 1], true) ? 1 : 0;
    }

    public function setTwigEnvironment(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function saveCredentials($pid, $pwd, $userName, $loginUsername, $forced_reset_disable): array
    {
        $trustedEmail = $this->getTrustedEmailForPid($pid);
        $clear_pass = $pwd;
        $forced_reset_disable = !empty($forced_reset_disable) ? 1 : 0;

        $res = sqlStatement("SELECT * FROM patient_access_onsite WHERE pid=?", [$pid]);
        // we let module writers know we are about to update the patient portal credentials in case any additional stuff needs to happen
        // such as MFA update, other data tied to the portal credentials etc.
        $preUpdateEvent = new PortalCredentialsUpdatedEvent($pid);
        $preUpdateEvent->setUsername($userName ?? '')
            ->setLoginUsername($loginUsername ?? '');

        $updatedEvent = $this->kernel->getEventDispatcher()->dispatch($preUpdateEvent, PortalCredentialsUpdatedEvent::EVENT_UPDATE_PRE) ?? $preUpdateEvent;
        $query_parameters = [$updatedEvent->getUsername(), $updatedEvent->getLoginUsername()];
        $hash = (new AuthHash())->passwordHash($clear_pass);
        if (empty($hash)) {
            // Something is seriously wrong
            error_log('OpenEMR Error : OpenEMR is not working because unable to create a hash.');
            die("OpenEMR Error : OpenEMR is not working because unable to create a hash.");
        }
        // direct array set for performance. array_push is needy.
        $query_parameters[] = $hash;
        $query_parameters[] = $forced_reset_disable;
        $query_parameters[] = $pid;

        EventAuditLogger::getInstance()->newEvent(
            "patient-access",
            $this->authUser,
            $this->authProvider,
            1,
            "updated credentials",
            $pid,
            'open-emr',
            'dashboard'
        );
        if (sqlNumRows($res)) {
            sqlStatementNoLog("UPDATE patient_access_onsite SET portal_username=?, portal_login_username=?, portal_pwd=?, portal_pwd_status=? WHERE pid=?", $query_parameters);
        } else {
            sqlStatementNoLog("INSERT INTO patient_access_onsite SET portal_username=?,portal_login_username=?,portal_pwd=?,portal_pwd_status=?,pid=?", $query_parameters);
        }
        $postUpdateEvent = new PortalCredentialsUpdatedEvent($pid);
        $postUpdateEvent->setUsername($updatedEvent->getUsername())
            ->setLoginUsername($updatedEvent->getLoginUsername());

        // we let module writers know we have updated the patient portal credentials in case any additional stuff needs to happen
        // such as MFA update, other data tied to the portal credentials etc.
        $updatedEvent = $this->kernel->getEventDispatcher()->dispatch($preUpdateEvent, PortalCredentialsUpdatedEvent::EVENT_UPDATE_POST) ?? $preUpdateEvent;

        return [
            'uname' => $updatedEvent->getUsername()
            , 'login_uname' => $updatedEvent->getLoginUsername()
            , 'pwd' => $clear_pass
            , 'email_direct' => trim((string) $trustedEmail['email_direct'])
        ];
    }

    public function sendCredentialsEmail($pid, $pwd, $username, $loginUsername, $emailDirect): array
    {
        // Create the message
        $fhirServerConfig = new ServerConfig();
        $data = [
            'portal_onsite_two_enable' => OEGlobalsBag::getInstance()->getBoolean('portal_onsite_two_enable')
            , 'portal_onsite_two_address' => OEGlobalsBag::getInstance()->getString('portal_onsite_two_address')
            , 'enforce_signin_email' => OEGlobalsBag::getInstance()->getBoolean('enforce_signin_email')
            , 'uname' => $username
            , 'login_uname' => $loginUsername
            , 'pwd' => $pwd
            , 'email_direct' => trim((string) $emailDirect)
            , 'fhir_address' => $fhirServerConfig->getFhirUrl()
            , 'fhir_requirements_address' => $fhirServerConfig->getFhir3rdPartyAppRequirementsDocument()
        ];

        // we run the twigs through this filterTwigTemplateData function as we want module writers to be able to modify the passed
        // in $data value.  The rendered twig output ($twig->render) is returned from this function.
        $htmlMessage = $this->filterTwigTemplateData($pid, 'emails/patient/portal_login/message.html.twig', $data);
        $plainMessage = $this->filterTwigTemplateData($pid, 'emails/patient/portal_login/message.text.twig', $data);

        if ($this->emailLogin($pid, $htmlMessage, $plainMessage, $this->twig)) {
            return [
                'success' => true
                , 'plainMessage' => $plainMessage
            ];
        } else {
            return [
                'success' => false
                , 'plainMessage' => $plainMessage
            ];
        }
    }


    /**
     * Takes in a twig template and data for a given patient pid and notifies module listeners that we are about to
     * render a twig template and let them modify the data.   Note we do NOT allow the module writer to change the template
     * name here.
     *
     * @param $pid
     * @param $templateName
     * @param $data
     * @return mixed The rendered twig output
     */
    public function filterTwigTemplateData($pid, $templateName, $data)
    {

        $filterEvent = new PortalCredentialsTemplateDataFilterEvent($this->twig, $data);
        $filterEvent->setPid($pid);
        $filterEvent->setData($data);
        $filterEvent->setTemplateName($templateName);
        /**
         * @var \OpenEMR\Core\Kernel
         */
        $kernel = $this->kernel ?? null;
        if (!empty($kernel)) {
            $filterEvent = $this->kernel->getEventDispatcher()->dispatch($filterEvent, PortalCredentialsTemplateDataFilterEvent::EVENT_HANDLE);
        }
        $paramData = $filterEvent->getData();
        if (!is_array($paramData)) {
            $paramData = []; // safety
        }

        return $this->twig->render($templateName, $paramData);
    }

    public function getUniqueTrustedUsernameForPid($pid)
    {
        $trustedEmail = $this->getTrustedEmailForPid($pid);
        $row = $this->getOnsiteCredentialsForPid($pid);
        $trustedUserName = $trustedEmail['email_direct'];
// check for duplicate username
        $dup_check = sqlQueryNoLog("SELECT * FROM patient_access_onsite WHERE pid != ? AND portal_login_username = ?", [$pid, $trustedUserName]);
// make unique if needed
        if (!empty($dup_check)) {
            if (strpos((string) $trustedUserName, '@')) {
                $trustedUserName = str_replace("@", "$pid@", $trustedUserName);
            } else {
                // account name will be used and is unique
                $trustedUserName = '';
            }
        }
        if (!OEGlobalsBag::getInstance()->getBoolean('use_email_for_portal_username')) {
            $trustedUserName = $row['fname'] . $row['lname'] . $row['id'];
        }
        return $trustedUserName;
    }

    public function getOnsiteCredentialsForPid($pid)
    {
        $records = QueryUtils::fetchRecords("SELECT pd.*,pao.portal_username, pao.portal_login_username,pao.portal_pwd,pao.portal_pwd_status FROM patient_data AS pd LEFT OUTER JOIN patient_access_onsite AS pao ON pd.pid=pao.pid WHERE pd.pid=?", [$pid]);
        return $records[0] ?? null;
    }

    public function getTrustedEmailForPid($pid)
    {
        $trustedEmail = sqlQueryNoLog("SELECT email_direct, email FROM `patient_data` WHERE `pid`=?", [$pid]);
        $trustedEmail['email_direct'] = !empty(trim((string) $trustedEmail['email_direct'])) ? text(trim((string) $trustedEmail['email_direct'])) : text(trim((string) $trustedEmail['email']));
        return $trustedEmail;
    }

    public function getRandomPortalPassword(): string
    {
        return RandomGenUtils::generatePortalPassword();
    }

    private function emailLogin($patient_id, $htmlMsg, $plainMsg, Environment $twig): bool
    {
        $patientData = sqlQuery("SELECT * FROM `patient_data` WHERE `pid`=?", [$patient_id]);
        if ($patientData['hipaa_allowemail'] != "YES" || empty($patientData['email']) || empty(OEGlobalsBag::getInstance()->getString('patient_reminder_sender_email'))) {
            $this->logger->debug(
                "PatientAccessOnSiteService->emailLogin() Skipping email send",
                ['hipaa_allowemail' => $patientData['hipaa_allowemail']
                    , 'email' => empty($patientData['email']) ? "email is empty" : "patient has email"
                    , 'GLOBALS[patient_reminder_sender_email]' => OEGlobalsBag::getInstance()->getString('patient_reminder_sender_email')]
            );
            return false;
        }

        if (!($this->validEmail($patientData['email']))) {
            $this->logger->debug("PatientAccessOnSiteService->emailLogin() Skipping email send, email is invalid");
            return false;
        }

        if (!($this->validEmail(OEGlobalsBag::getInstance()->getString('patient_reminder_sender_email')))) {
            $this->logger->debug(
                "PatientAccessOnSiteService->emailLogin() Skipping email send, GLOBALS[patient_reminder_sender_email] is invalid",
                ['GLOBALS[patient_reminder_sender_email]' => OEGlobalsBag::getInstance()->getString('patient_reminder_sender_email')]
            );
            return false;
        }
        $mail = new MyMailer();
        $pt_name = $patientData['fname'] . ' ' . $patientData['lname'];
        $pt_email = $patientData['email'];
        $email_subject = xl('Access Your Patient Portal') . ' / ' . xl('3rd Party API Access');
        $email_sender = OEGlobalsBag::getInstance()->getString('patient_reminder_sender_email');
        $mail->AddReplyTo($email_sender, $email_sender);
        $mail->SetFrom($email_sender, $email_sender);
        $mail->AddAddress($pt_email, $pt_name);
        $mail->Subject = $email_subject;
        $mail->MsgHTML($htmlMsg);
        $mail->AltBody = $plainMsg;
        $mail->IsHTML(true);

        if ($mail->Send()) {
            return true;
        } else {
            $email_status = $mail->ErrorInfo;
            $this->logger->error("Failed to send email through Mymailer: {ErrorInfo}", ['ErrorInfo' => $email_status]);
            return false;
        }
    }

    private function validEmail($email): bool
    {
        return ValidationUtils::isValidEmail($email);
    }
}
