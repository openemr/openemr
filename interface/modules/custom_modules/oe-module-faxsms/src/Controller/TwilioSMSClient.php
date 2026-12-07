<?php

/**
 * Twilio Fax SMS Controller
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use DateTime;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Contracts\SmsChannelInterface;
use OpenEMR\Modules\FaxSMS\RestClient\Twilio\Rest\Client;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

class TwilioSMSClient extends AppDispatch implements SmsChannelInterface
{
    public $baseDir;
    public $uriDir;
    public $serverUrl;
    public $credentials;
    protected CryptoInterface $crypto;
    private $sid;
    private $appKey;
    private $appSecret;
    /**
     * @var mixed|string
     */
    private mixed $accountSID;
    /**
     * @var mixed|string
     */
    private mixed $authToken;

    public function __construct(private readonly Request $request)
    {
        if (empty(OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null)) {
            throw new RuntimeException(xlt("Access denied! Module not enabled"));
        }
        $this->crypto = ServiceContainer::getCrypto();
        $this->baseDir = OEGlobalsBag::getInstance()->getString('temporary_files_dir');
        $this->uriDir = OEGlobalsBag::getInstance()->get('OE_SITE_WEBROOT');
        $this->credentials = $this->getCredentials();
        parent::__construct();
    }

    /**
     * @param $dateFrom
     * @param $dateTo
     * @return void
     */
    public function fetchSMSFilteredList(string $dateFrom, string $dateTo): void
    {
    }

    /**
     * @param $uiDateRangeFlag
     * @return false|string|null
     */
    public function fetchSMSList(bool $uiDateRangeFlag = true): false|string|null
    {
        return $this->_getPending();
    }

    /**
     * @return array|mixed
     */
    public function getCredentials(): mixed
    {
        $credentials = AppDispatch::getSetup();
        $this->accountSID = $credentials['username'] ?? '';
        $this->authToken = $credentials['password'] ?? '';
        $this->sid = $credentials['username'] ?? '';
        $this->appKey = $credentials['appKey'] ?? '';
        $this->appSecret = $credentials['appSecret'] ?? '';
        $this->serverUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
        $this->uriDir = $this->serverUrl . $this->uriDir;

        return $credentials;
    }

    public function sendSMS(?string $toPhone = '', string $subject = '', string $message = '', string $from = ''): mixed
    {
        // The SMS route calls this with no arguments and sends the posted fields.
        // Internal callers pass their own values, so a blank one never picks up request input.
        if (func_num_args() === 0) {
            $toPhone = $this->request->request->getString('phone');
            $from = $this->request->request->getString('from');
            $message = $this->request->request->getString('comments');
        }
        if ($toPhone === null || $toPhone === '') {
            return xlt('Error: no recipient phone number.');
        }

        $toPhone = $this->formatPhone($toPhone);
        if ($toPhone === '') {
            return xlt('Error: no recipient phone number.');
        }
        $from = empty($from) ? $this->formatPhone($this->credentials['smsNumber']) : $this->formatPhone($from);
        try {
            $twilio = new Client($this->appKey, $this->appSecret, $this->sid);
            $message = $twilio->messages->create(
                $toPhone,
                [
                    "body" => text($message),
                    "from" => attr($from)
                ]
            );
        } catch (Throwable $e) {
            $message = $e->getMessage();
            return text('Error: ' . $message);
        }
        return text($message->sid);
    }

    /**
     * @param array $acl
     * @return int
     */
    public function authenticate(array $acl = ['patients', 'appt']): int
    {
        // did construct happen...
        if (empty($this->credentials)) {
            $this->credentials = $this->getCredentials();
        }
        if (!$this->sid || !$this->authToken) {
            return 0;
        }
        [$s, $v] = $acl;
        return $this->verifyAcl($s, $v);
    }

    /**
     * @return false|string|void
     */
    public function _getPending()
    {
        $dateFrom = $this->getRequest('datefrom');
        $dateTo = $this->getRequest('dateto');

        if (!$this->authenticate()) {
            return $this->authErrorDefault;
        }
        try {
            // dateFrom and dateTo
            $timeFrom = 'T00:00:01Z';
            $timeTo = 'T23:59:59Z';
            $dateFrom = trim((string)$dateFrom) . $timeFrom;
            $dateTo = trim((string)$dateTo) . $timeTo;

            try {
                $twilio = new Client($this->appKey, $this->appSecret, $this->sid);
                $messages = $twilio->messages->read([
                    "dateSentAfter" => $dateFrom,
                    "dateSentBefore" => $dateTo
                ], 100);
            } catch (Throwable $e) {
                $message = $e->getMessage();
                $emsg = xlt('Report to Administration');
                return json_encode(['error' => $message . " : " . $emsg]);
            }

            $responseMsgs = [];
            $responseMsgs[0] = '';
            $responseMsgs[1] = '';
            $responseMsgs[2] = xlt('Not Implemented');
            foreach ($messages as $messageStore) {
                $id = $messageStore->sid;
                $uri = $messageStore->uri;
                $to = $messageStore->to;
                $from = $messageStore->from;
                $status = $messageStore->status;
                // purge failed. a day is enough time to report.
                if ($status && $messageStore->dateCreated !== null) {
                    $d1 = new DateTime($messageStore->dateCreated->format('Ymd Hi'));
                    $d2 = new DateTime(gmdate('Ymd Hi', time()));
                    $dif = $d1->diff($d2);
                    $interval = ($dif->d * 24) + $dif->h;
                    /* interval for future */
                }
                $vreply = '';
                if ($status != 'failed' && $this->formatPhone($this->credentials['smsNumber']) != $messageStore->from) {
                    $vreply = "<a href='javaScript:' onclick=messageReply(" . attr_js($messageStore->from) . ")>
                            <span class='mx-1 fa fa-reply'></span></a>";
                } else {
                    $vreply = "<a href='#' title='SMS failure'> <span class='fa fa-file-pdf text-danger'></span></a></br>";
                }
                $utc_time = $messageStore->dateUpdated !== null
                    ? strtotime($messageStore->dateUpdated->format('Ymd His') . ' UTC')
                    : time();
                $updateDate = date('M j Y g:i:sa T', $utc_time);
                if (strtolower((string)$messageStore->direction) != "outbound-api") {
                    $responseMsgs[0] .= "<tr><td>" . text($updateDate) . "</td><td>" . text($messageStore->direction) . "</td><td>" . text($messageStore->body) . "</td><td>" . text($from) . "</td><td>" . text($to) . "</td><td>" . text($status) . "</td><td>" . $vreply . "</td></tr>";
                } else {
                    $responseMsgs[1] .= "<tr><td>" . text($updateDate) . "</td><td>" . text($messageStore->direction) . "</td><td>" . text($messageStore->body) . "</td><td>" . text($from) . "</td><td>" . text($to) . "</td><td>" . text($status) . "</td><td>" . $vreply . "</td></tr>";
                }
            }
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $responseMsgs = "<tr><td>" . text($message) . " : " . xlt('Report to Administration') . "</td></tr>";
            echo json_encode(['error' => $responseMsgs]);
            exit();
        }
        if (empty($responseMsgs)) {
            $responseMsgs = "empty";
        }
        echo json_encode($responseMsgs);
        exit();
    }

    /**
     * @return false|string
     */
    public function getUser(): bool|string
    {
        $id = $this->getRequest('uid');
        $query = "SELECT * FROM users WHERE id = ?";
        $result = sqlStatement($query, [$id]);
        $u = [];
        foreach ($result as $row) {
            $u[] = $row;
        }
        $u = $u[0];
        $r = [$u['fname'], $u['lname'], $u['fax'], $u['facility']];

        return json_encode($r);
    }

    /**
     * @return string
     */
    public function getCallLogs(): string
    {
        return xlt('Not Implemented');
    }

    /**
     * @return null
     */
    protected function index(): null
    {
        global $pid;
        $this->openRequestedPatient();
        if (empty($pid)) {
            $pid = $this->getSession('pid', '');
        }
        return null;
    }

    /**
     * @return string|bool
     */
    public function fetchReminderCount(): string|bool
    {
        return 0;
    }

}
