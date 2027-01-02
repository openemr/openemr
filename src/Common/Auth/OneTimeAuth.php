<?php

/**
 * OneTimeAuth Class
 * Service for Onetime token creation, routing and auth
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023 - 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth;

use DateInterval;
use DateTime;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\Exception\OneTimeAuthException;
use OpenEMR\Common\Auth\Exception\OneTimeAuthExpiredException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\RandomGenUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PatientPortalService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class OneTimeAuth
{
    /**
     * Built-in fallback cap on the number of consumption attempts allowed for a
     * token that requires a PIN, regardless of the other policy flags. Because a
     * token's access_count is incremented on every POST consumption attempt
     * (including a wrong PIN), this bounds PIN guessing even when a caller does
     * not also set enforce_onetime_use. Administrators can override the effective
     * cap with the 'portal_onetime_max_pin_attempts' global; this constant is used
     * when that setting is unset or non-positive so the throttle can never be
     * disabled outright.
     */
    public const MAX_PIN_ATTEMPTS = 5;

    private readonly LoggerInterface $systemLogger;
    private readonly SessionInterface $session;
    private readonly OEGlobalsBag $globalsBag;

    /**
     * @param string $context context = portal, patient etc.
     * @param string $scope   scope = portal/service tasks (reset, register).
     * @param string $profile
     */
    public function __construct(
        private $context = 'portal',
        private $scope = 'redirect',
        private $profile = 'default',
        ?LoggerInterface $logger = null,
    ) {
        $this->systemLogger = $logger ?? ServiceContainer::getLogger();
        $this->session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->globalsBag = OEGlobalsBag::getInstance();
    }

    private static function generatePortalPin(): string
    {
        return RandomGenUtils::produceRandomString(6, '0123456789');
    }

    /**
     * @throws \Exception
     *
     *   $p[
     *   'pid' => '', // required for most onetime auth
     *   'target_link' => '', // Onetime endpoint.
     *   'redirect_link' => '', // Where to redirect the user after auth.
     *   'enabled_datetime' => 'NOW', // Use a datetime if wish to enable for a future date.
     *   'expiry_interval' => 'PT15M', // Always PTxx{Sec,Min,Day} PeriodTime.
     *   'email' => '', // Email to send the onetime pin to.
     *   // Array of actions to be stored within encrypted token and retrieved in decodePortalOneTime() then passed to authorization.
     *   'actions' => [
     *        'enforce_onetime_use' => true, // Enforces the onetime token to be used only once.
     *        'extend_portal_visit' => false, // Extends the portal visit by not forcing logout redirect.
     *        'enforce_auth_pin' => false, // Requires the pin to be entered.
     *        'max_access_count' => 0, // 0 = unlimited.
     *     ]
     */
    public function createPortalOneTime(array $p): array|bool
    {
        $passed_in_pid = $p['pid'] ?? 0;
        $valid = PatientPortalService::isValidPortalPatient($passed_in_pid);
        if (empty($valid['valid'] ?? null) || empty($passed_in_pid)) {
            throw new RuntimeException(xlt("Invalid Pid or patient not found!"));
        }
        $email = ($valid['email'] ?? '') ?: ($p['email'] ?? '');
        $date_base = ($p['enabled_datetime'] ?? null) ?: 'NOW';
        $expiry = new DateTime($date_base);
        $expiry->add(new DateInterval($p['expiry_interval'] ?? 'PT15M'));
        $token = RandomGenUtils::createUniqueToken(RandomGenUtils::DEFAULT_TOKEN_LENGTH);
        $pin = self::generatePortalPin();
        if (empty($p['pid']) || empty($token)) {
            $err = xlt("Onetime failed with missing PID or the token creation failed");
            $this->systemLogger->error($err);
            throw new RuntimeException($err);
        }

        $redirect_raw = trim((string)($p['redirect_link'] ?? null));
        if (!empty($p['target_link'] ?? null)) {
            $site_addr = trim($p['target_link']);
        } elseif ($this->context == 'portal') {
            $site_addr = trim($this->globalsBag->getString('portal_onsite_two_address'));
        } else {
            $err = xlt("Onetime creation failed. Missing site address!");
            $this->systemLogger->error($err);
            throw new RuntimeException($err);
        }

        // default actions.
        $actionDefaults = [
            'enforce_onetime_use' => false, // Enforces the onetime token to be used only once.
            'extend_portal_visit' => true, // Extends the portal visit by not forcing logout redirect.
            'enforce_auth_pin' => false, // Requires the pin to be entered.
            'max_access_count' => 0, // 0 = unlimited.
        ];
        $actions = array_merge($actionDefaults, $p['actions'] ?? []); // from event data.

        // Create the encoded link and return the onetime token data set
        $rtn['encoded_link'] = $this->encodeLink($site_addr, $token);
        $rtn['onetime_token'] = $token;
        $rtn['pin'] = $pin;
        $rtn['email'] = $email;

        // Save the onetime token to the database
        $save = $this->insertOnetime($passed_in_pid, $pin, $token, $redirect_raw, $expiry->format('U'), $this->scope, $this->profile, $actions);
        if (empty($save)) {
            $err = xlt("Onetime save failed!");
            $this->systemLogger->error($err);
            throw new RuntimeException($err);
        }

        $this->systemLogger->debug(xlt("New standard onetime token created and saved successfully."));

        return $rtn;
    }

    /**
     * @throws OneTimeAuthExpiredException
     * @throws OneTimeAuthException
     */
    public function decodePortalOneTime($onetime_token, $logUpdate = true): array
    {
        $auth = false;
        $rtn = [];
        $rtn['pid'] = 0;
        $rtn['pin'] = null;
        $rtn['redirect'] = null;
        $rtn['error'] = null;
        $one_time = '';
        $t_info = [];

        $one_time = is_string($onetime_token) ? $onetime_token : '';
        $tokenFingerprint = $one_time !== '' ? substr($one_time, 0, 6) . '...' : '<empty>';
        if (strlen($one_time) === RandomGenUtils::DEFAULT_TOKEN_LENGTH && ctype_alnum($one_time)) {
            $t_info = $this->getOnetime($one_time);
            if (!empty($t_info['pid'] ?? 0)) {
                $auth = sqlQueryNoLog("Select * From patient_access_onsite Where `pid` = ?", [$t_info['pid']]);
            }
        } else {
            $this->systemLogger->error("Onetime token invalid format", ['token' => $tokenFingerprint]);
        }
        if (!$auth) {
            $this->systemLogger->error("Onetime decode failed", ['token' => $tokenFingerprint]);
            throw new OneTimeAuthException("Onetime decode failed");
        }

        $validate = $t_info['expires'];
        if ($validate <= time()) {
            $rtn['error'] = xlt("Your one time credential reset link has expired. Reset and try again.") . "time:$validate time:" . time();
            $this->systemLogger->error($rtn['error']);
            throw new OneTimeAuthExpiredException($rtn['error'], $auth['pid']);
        }
        $redirect = $t_info['redirect_url'] ?? null;

        // Enforce the per-token consumption policy carried in onetime_actions.
        // This runs before the access_count increment below and for both the GET
        // (form render, logUpdate=false) and POST (processOnetime, logUpdate=true)
        // paths, so a token that has already reached its configured limit is
        // rejected rather than replayed or brute-forced.
        $actions = is_array($t_info['onetime_actions'] ?? null) ? $t_info['onetime_actions'] : [];
        $accessCountRaw = $t_info['access_count'] ?? 0;
        $accessCount = is_numeric($accessCountRaw) ? (int) $accessCountRaw : 0;
        if (self::usageLimitReached($actions, $accessCount, $this->pinAttemptLimit())) {
            $this->systemLogger->error("Onetime token refused: usage limit reached", ['token' => $tokenFingerprint]);
            throw new OneTimeAuthException("Onetime token usage limit reached");
        }

        $rtn['pid'] = $auth['pid'];
        $rtn['pin'] = $t_info['onetime_pin'];
        $rtn['redirect'] = $redirect;
        $rtn['username'] = $auth['portal_username'];
        $rtn['login_username'] = $auth['portal_login_username'];
        $rtn['portal_pwd'] = $auth['portal_pwd'];
        $rtn['onetime_decrypted'] = $one_time;
        $rtn['actions'] = $t_info['onetime_actions'] ?? [];

        if ($logUpdate) {
            $this->updateOnetime($auth['pid'], $one_time);
            $this->systemLogger->debug("Onetime successfully decoded", ['token' => $tokenFingerprint]);
        }

        return $rtn;
    }

    private function encodeLink(string $site_addr, string $token_encrypt): string
    {
        $site_id = $this->session->get('site_id', 'default');
        if (stripos($site_addr, "portal") !== false) {
            $site_addr = strtok($site_addr, '?');
            if (stripos($site_addr, "index.php") !== false) {
                $site_addr = dirname($site_addr);
            }
            if (str_ends_with($site_addr, '/')) {
                $site_addr = substr($site_addr, 0, -1);
            }
        }
        $format = "%s&%s";
        if (stripos((string)$site_addr, "?") === false) {
            $format = "%s?%s";
        }
        // Use RFC3986 so + and / in base64-like tokens are encoded as %2B and %2F,
        // preventing query string parsing from turning + into space (issue #10517).
        $enc_type = PHP_QUERY_RFC3986;
        if ($this->scope == 'register') {
            $encoded_link = sprintf($format, attr($site_addr), http_build_query([
                'forward_email_verify' => $token_encrypt,
                'site' => $site_id
            ], '', '&', $enc_type));
        } elseif ($this->scope == 'reset_password') {
            $encoded_link = sprintf($format, attr($site_addr), http_build_query([
                'forward' => $token_encrypt,
                'site' => $site_id
            ], '', '&', $enc_type));
        } else {
            $encoded_link = sprintf($format, attr($site_addr), http_build_query([
                'service_auth' => $token_encrypt,
                'site' => $site_id
            ], '', '&', $enc_type));
        }
        $this->systemLogger->debug("Onetime link " . text($encoded_link) . " encoded");

        return $encoded_link;
    }

    public function insertOnetime($pid, $onetime_pin, $onetime_token, $redirect_url, $expires, $scope = '', $profile = '', $actions = []): int
    {
        $actions = json_encode($actions);
        $bind = [$pid, $this->session->get('authUserID', null), $this->context, $onetime_pin, $onetime_token, $redirect_url, $expires, $scope, $profile, $actions];
        $sql = "INSERT INTO `onetime_auth` (`id`, `pid`, `create_user_id`, `context`, `onetime_pin`, `onetime_token`, `redirect_url`, `expires`, `date_created`, `scope`, `profile`, `onetime_actions`) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, current_timestamp(), ?, ?, ?)";

        return sqlInsert($sql, $bind);
    }

    public function updateOnetime($pid, #[\SensitiveParameter] $token, $ip = null): bool|array|null
    {
        $access_ip = $ip ?: $_SERVER['REMOTE_ADDR'] ?? null;
        $sql = "UPDATE `onetime_auth` SET `remote_ip` = ?, `last_accessed` = current_timestamp(), `access_count` = `access_count`+1 WHERE `pid` = ? AND `onetime_token` = ?";

        return sqlQuery($sql, [$access_ip, $pid, $token]);
    }

    public function getOnetime(#[\SensitiveParameter] $token, $pid = null): bool|array|null
    {
        $sql = "SELECT * FROM `onetime_auth` WHERE `onetime_token` Like BINARY ? LIMIT 1";
        $bind = [$token];
        if ($pid) {
            $bind = [$pid, $token];
            $sql = "SELECT * FROM `onetime_auth` WHERE `pid` = ? AND `onetime_token` = ? LIMIT 1";
        }
        $data = sqlQuery($sql, $bind);
        $data['onetime_actions'] = json_decode($data['onetime_actions'] ?? [], true);
        return $data;
    }

    /**
     * Decide whether a token has already reached its configured consumption
     * policy and must be refused. The token's access_count is incremented on
     * every POST consumption attempt (including a failed PIN), so enforcing these
     * flags against it throttles both token replay and PIN brute force without
     * any schema change.
     *
     * @param array<array-key, mixed> $actions Decoded onetime_actions for the token.
     * @param int   $accessCount     Current onetime_auth.access_count for the token.
     * @param int   $maxPinAttempts  Effective cap for PIN-protected tokens (see
     *                               MAX_PIN_ATTEMPTS / the portal_onetime_max_pin_attempts global).
     * @return bool True when the token must be rejected.
     */
    public static function usageLimitReached(array $actions, int $accessCount, int $maxPinAttempts = self::MAX_PIN_ATTEMPTS): bool
    {
        // One-time tokens are spent by the first consumption attempt.
        if (!empty($actions['enforce_onetime_use']) && $accessCount > 0) {
            return true;
        }

        // Explicit cap set by the caller (0 = unlimited).
        $maxAccessRaw = $actions['max_access_count'] ?? 0;
        $maxAccess = is_numeric($maxAccessRaw) ? (int) $maxAccessRaw : 0;
        if ($maxAccess > 0 && $accessCount >= $maxAccess) {
            return true;
        }
        // Hard safety cap on PIN-protected tokens, independent of the flags above,
        // so PIN guessing is always bounded.
        return !empty($actions['enforce_auth_pin']) && $accessCount >= $maxPinAttempts;
    }

    /**
     * Effective per-token PIN-attempt cap: the 'portal_onetime_max_pin_attempts'
     * global when configured to a positive value, otherwise the built-in
     * MAX_PIN_ATTEMPTS default. The throttle cannot be disabled with 0/blank.
     */
    private function pinAttemptLimit(): int
    {
        $configured = $this->globalsBag->getInt('portal_onetime_max_pin_attempts');

        return $configured > 0 ? $configured : self::MAX_PIN_ATTEMPTS;
    }

    /**
     * Strict, constant-time PIN comparison. Rejects non-string input and any
     * numeric-equivalent form of the expected PIN (leading-zero, scientific
     * notation, decimal, zero-padded), which a loose (!=) compare would accept.
     *
     * @param mixed $expected  The stored PIN.
     * @param mixed $submitted The client-supplied value.
     */
    public static function pinMatches(mixed $expected, mixed $submitted): bool
    {
        if (!is_string($submitted) || !is_scalar($expected)) {
            return false;
        }

        return hash_equals((string)$expected, $submitted);
    }

    public function processOnetime(#[\SensitiveParameter] $token): array
    {
        try {
            $auth = $this->decodePortalOneTime($token);
            if ($auth["actions"]["enforce_auth_pin"]) {
                $this->systemLogger->debug("Pin auth required");
                // Strict, constant-time comparison. A loose (!=) compare treats two
                // numeric strings as numbers, so "012345" would match "12345",
                // "12345e0", "12345.0" etc.; hash_equals plus the is_string guard in
                // pinMatches() blocks those type-juggling equivalents.
                if (!self::pinMatches($auth['pin'], $_POST['login_pin'] ?? null)) {
                    $this->systemLogger->error("Failed Pin auth");
                    throw new OneTimeAuthException(xlt("Pin Authentication Failed! Contact administrator."));
                }
            }
        } catch (OneTimeAuthExpiredException $e) {
            $this->systemLogger->error("Failed " . $e->getMessage());
            throw new OneTimeAuthException(xlt("Decode Authentication Failed! Contact administrator."), previous: $e);
        }
        if (!empty($auth['error'] ?? null)) {
            $this->systemLogger->error("Failed " . $auth['error']);
            unset($auth);
            throw new OneTimeAuthException(xlt("Authentication Failed! Contact administrator."));
        }

        $lookupPid = $auth['pid'] ?? null;
        $patientId = null;
        if (is_int($lookupPid)) {
            $patientId = $lookupPid;
        } elseif (is_string($lookupPid) && ctype_digit($lookupPid)) {
            $patientId = (int) $lookupPid;
        }
        if ($patientId !== null && $patientId > 0) {
            EventAuditLogger::getInstance()->setRequestPatientId($patientId);
        }
        $patientService = new PatientService();
        $patient = $patientService->findByPid($auth['pid']);

        // preserve session for target use
        $this->session->set('pid', $auth['pid']);
        $this->session->set('auth_pin', $auth['pin']);
        $this->session->set('auth_scope', $this->scope);
        $this->session->set('redirect_target', $auth['redirect']);
        $this->session->set('onetime', $auth['portal_pwd']);
        $this->session->set('patient_portal_onsite_two', 1);
        $this->session->set('onetime_actions', $auth['actions']);

        // set up the other variables needed for the session interaction
        // this was taken from portal/get_patient_info.php
        $userService = new UserService();
        $tmp = $userService->getUser($patient['providerID']);
        $this->session->set('providerName', ($tmp['fname'] ?? '') . ' ' . ($tmp['lname'] ?? ''));
        $this->session->set('providerUName', $tmp['username'] ?? null);
        $this->session->set('sessionUser', '-patient-');
        $this->session->set('providerId', $patient['providerID'] ?: 'undefined');
        $this->session->set('ptName', $patient['fname'] . ' ' . $patient['lname']);
        // never set authUserID though authUser is used for ACL!
        $this->session->set('authUser', 'portal-user');
        $this->session->set('portal_username', $auth['username']); // required by portal/handle_note.php
        $this->session->set('portal_login_username', $auth['login_username']); // required by portal/handle_note.php

        // Set up the csrf private_key (for the patient portal)
        //  Note this key always remains private and never leaves server session. It is used to create
        //  the csrf tokens.

        $extend = ($auth['actions']['extend_portal_visit'] ?? 1) ? 1 : 0;
        $this->session->set('portal_visit_extended', $extend);

        CsrfUtils::setupCsrfKey($this->session);
        header('Location: ' . $auth['redirect']);

        // allows logging and any other processing to be handled on the return
        return $auth;
    }
}
