<?php

/**
 * Clickatell SMS Controller
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Contracts\SmsChannelInterface;
use Symfony\Component\HttpFoundation\Request;

class ClickatellSMSClient extends AppDispatch implements SmsChannelInterface
{
    public function __construct(private readonly Request $request)
    {
        if (empty(OEGlobalsBag::getInstance()->get('oefax_enable_sms') ?? null)) {
            throw new \RuntimeException(xlt("Access denied! Module not enabled"));
        }
        parent::__construct();
    }

    /**
     * @return string
     */
    public function sendSMS(?string $toPhone = '', string $subject = '', string $message = '', string $from = ''): string
    {
        // If this is made as an API call we need to check authorization.
        $authErrorMsg = $this->authenticate(); // currently default is only admin can send SMS. check with author!
        if ($authErrorMsg !== 1) {
            return text(js_escape($authErrorMsg));
        }

        // The SMS route calls this with no arguments and sends the posted fields.
        // Internal callers pass their own values, so a blank one never picks up request input.
        if (func_num_args() === 0) {
            $toPhone = $this->request->request->getString('phone');
            $message = $this->request->request->getString('comments');
        }
        if ($toPhone === null || $toPhone === '') {
            return xlt('Error: no recipient phone number.');
        }

        /* Reformat $toPhone number */
        $cleanup_chr =  ["+", " ", "(", ")", "\r", "\n", "\r\n"];
        $toPhone = str_replace($cleanup_chr, "", $toPhone);
        if ($toPhone === '') {
            return xlt('Error: no recipient phone number.');
        }
        if (!str_starts_with($toPhone, "1")) {
            $toPhone = "1" . $toPhone;
        }

        $credentials = $this->getCredentials();
        $credentials = is_array($credentials) ? $credentials : [];
        $appKey = $credentials['appKey'] ?? null;
        $fromPhone = $credentials['phone'] ?? null;
        // loadSetup() fills missing credentials with '', so reject empty values too.
        if (!is_string($appKey) || $appKey === '' || !is_string($fromPhone) || $fromPhone === '') {
            return xlt('Error: Clickatell credentials are not set up.');
        }

        $url = 'https://platform.clickatell.com/messages/http/send?' . http_build_query([
            'apiKey' => $appKey,
            'to' => $toPhone,
            'from' => $fromPhone,
            'content' => $message,
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->fetchUrl($url);
        if ($response === null) {
            return xlt('Error: could not reach Clickatell.');
        }

        $json = json_decode($response, true);
        if ($json['responseCode'] < 400) {
            if ($json['messages'][0]['accepted']) {
                return xlt('Message Sent');
            }
        }

        return text('Error: ' . $response);
    }

    /**
     * Fetch a URL and return the response body, including the body of an
     * HTTP error response, or null when the request fails outright.
     */
    protected function fetchUrl(string $url): ?string
    {
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
            ],
        ]);
        $response = file_get_contents($url, false, $context);
        return $response === false ? null : $response;
    }

    /**
     * @return string|bool
     */
    public function fetchReminderCount(): string|bool
    {
        return 0;
    }

    /**
     * @param $uiDateRangeFlag
     * @return false|string|null
     */
    public function fetchSMSList($uiDateRangeFlag = true): false|string|null
    {
        return "[]"; // Caller expects JSON result, not HTML;
    }

    /**
     * @return string
     */
    public function getCallLogs(): string
    {
        return xlt('Not Supported');
    }

    /**
     * @param $acl
     * @return int
     */
    public function authenticate($acl = ['patients', 'appt']): int
    {
        [$s, $v] = $acl;
        return $this->verifyAcl($s, $v);
    }
}
