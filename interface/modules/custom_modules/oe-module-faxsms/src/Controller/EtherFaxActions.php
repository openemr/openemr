<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use Doctrine\DBAL\Exception as DBALException;
use Exception;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Modules\FaxSMS\Contracts\FaxChannelInterface;
use OpenEMR\Modules\FaxSMS\Contracts\FaxDocumentDisposalInterface;
use OpenEMR\Modules\FaxSMS\EtherFax\EtherFaxClient;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxResult;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxStatus;
use OpenEMR\Modules\FaxSMS\Exception\FaxDocumentAccessException;
use OpenEMR\Modules\FaxSMS\Service\FaxMailer;
use OpenEMR\Modules\FaxSMS\Service\FaxUploadStaging;
use OpenEMR\Services\ImageUtilities\HandleImageService;
use Symfony\Component\HttpFoundation\Request;

class EtherFaxActions extends AppDispatch implements FaxChannelInterface, FaxDocumentDisposalInterface
{
    use FaxDocumentDisposalTrait;

    // Poll a forwarded fax three times, five seconds apart. See waitForForwardedFax() for the worst case.
    private const FORWARD_POLL_ATTEMPTS = 3;
    private const FORWARD_POLL_SECONDS = 5;

    public static $timeZone;
    protected string $baseDir = '';
    protected $credentials;
    public string $portalUrl;
    protected CryptoInterface $crypto;
    private readonly EtherFaxClient $client;
    private readonly FaxUploadStaging $uploadStaging;

    public function __construct(Request $request)
    {
        if (empty(OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? null)) {
            throw new \Exception(xlt("Access denied! Module not enabled"));
        }

        $this->crypto = ServiceContainer::getCrypto();
        $this->uploadStaging = FaxUploadStaging::create();
        $this->baseDir = OEGlobalsBag::getInstance()->getString('temporary_files_dir');
        $this->credentials = $this->getCredentials();
        $this->client = new EtherFaxClient();
        $this->client->setCredentials(
            $this->credentials['account'] ?? '',
            $this->credentials['username'] ?? '',
            $this->credentials['password'] ?? '',
            $this->credentials['appKey'] ?? ''
        );
        $this->portalUrl = "https://clients.connect.etherfax.net/Account/Login";
        parent::__construct($request);
    }

    public function getCredentials(): mixed
    {
        return AppDispatch::getSetup();
    }

    /**
     * Count of inbound faxes waiting to be read, for the main menu badge.
     *
     * Read live from the EtherFax inbox (unread), the same thing the other
     * fax vendors report, so the count is current without downloading the
     * faxes. If the account cannot be reached or the inbox request fails,
     * the count of received faxes still in the local queue is returned
     * instead (sent faxes are not counted).
     * A real unread count of 0 is returned as 0.
     */
    public function fetchReminderCount(): string
    {
        if ($this->authenticate()) {
            $unread = $this->client->getUnreadFaxCount();
            if ($unread !== null) {
                return (string)$unread;
            }
        }

        return (string)$this->fetchQueueCount();
    }

    public function pollAndInsertAllPendingFax(): int
    {
        // authenticate and return if not successful. security measure
        if (!$this->authenticate()) {
            error_log('Error: Authentication failed polling fax server.');
            return 0;
        }
        $c = 0;
        while ($fax = $this->client->getNextUnreadFax(true)) {
            $c++;
            if ($c > 20) {
                break;
            }
            if (!empty($fax->JobId)) {
                if ($this->client->setFaxReceived($fax->JobId)) {
                    $this->insertFaxQueue($fax);
                }
            }
        }
        // return the count of faxes processed
        return $c;
    }

    public function faxProcessUploads(): string
    {
        $upload = $_FILES['fax'] ?? null;
        return is_array($upload)
            ? $this->uploadStaging->processUpload($this->baseDir, $upload)
            : '';
    }

    /**
     * TODO: decrypt document
     *
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function sendFax(): string
    {
        if (!$this->authenticate()) {
            return json_encode(['success' => false, 'message' => $this->authErrorDefault]);
        }
        $isContent = $this->getRequest('isContent');
        $file = $this->getRequest('file');
        $docId = $this->getRequest('docid');
        $phone = $this->formatPhone($this->getRequest('phone', ''));
        $isDocuments = (bool)$this->getRequest('isDocuments');
        $email = $this->getRequest('email');
        $hasEmail = $this->validEmail($email);
        $smtpEnabled = !empty(OEGlobalsBag::getInstance()->getString('SMTP_PASS') ?? null) && !empty(OEGlobalsBag::getInstance()->getString('SMTP_USER') ?? null);

        $user = $this::getLoggedInUser();
        $facility = substr((string)($user['facility'] ?? ''), 0, 20);
        $csid = $this->formatPhone($this->credentials['phone'] ?? '');
        $tag = $user['username'] ?? '';
        $fileName = '';

        // Validate the file path. Every existing file the request names must
        // be under send/, whatever flags come with it: inline content
        // (`isContent`) is bytes, never a path, so it can't exempt a path. A
        // patient document send names the document's own storage path, which
        // is never under send/; it is read by document id below, so the path
        // isn't used.
        $allowedTempDir = realpath($this->baseDir . '/send/');
        if (!$isDocuments) {
            if (str_starts_with((string)$file, 'file://')) {
                $file = substr((string)$file, 7);
            }
            if (is_string($file) && is_file($file)) {
                $realPath = realpath($file);
                $allowedRoot = $allowedTempDir !== false
                    ? rtrim($allowedTempDir, DIRECTORY_SEPARATOR)
                    : false;
                // Require an exact match or a true child path; a bare prefix
                // check would let a sibling like ".../send_evil" slip through.
                $withinAllowed = $realPath !== false
                    && $allowedRoot !== false
                    && ($realPath === $allowedRoot
                        || str_starts_with($realPath, $allowedRoot . DIRECTORY_SEPARATOR));
                if ($realPath === false || !$withinAllowed) {
                    error_log("Path traversal blocked: " . ($realPath === false ? $file : $realPath));
                    return xlt('Error: Invalid file location');
                }
                $file = str_replace("\\", "/", $realPath);
                $fileName = pathinfo($file, PATHINFO_BASENAME);
            } elseif (empty($isContent)) {
                return xlt('Error: No Fax content');
            }
        }

        // Decrypt the staged upload to a per-request plaintext tempnam
        // and continue with that as $file. Pattern guard scopes the
        // cleanup we'll do below to files this controller staged via
        // FaxUploadStaging, leaving caller-managed temp files alone.
        $stagedPath = null;
        $plainStagePath = null;
        if (
            empty($isContent)
            && !$isDocuments
            && is_string($file)
            && is_file($file)
            && $this->uploadStaging->isStagedUploadPath($file)
        ) {
            $plainStagePath = $this->uploadStaging->decryptStagedToTemp($file);
            if ($plainStagePath === null) {
                return xlt('Error: Failed to read fax content');
            }
            $stagedPath = $file;
            $file = $plainStagePath;
            $fileName = pathinfo($file, PATHINFO_BASENAME);
        }

        // If document mode, load from Document table instead, enforcing the
        // document ACLs and patient ownership for the request-supplied id.
        if ($isDocuments) {
            try {
                $document = $this->readAuthorizedFaxDocument($docId);
            } catch (FaxDocumentAccessException $e) {
                return $e->getMessage();
            }
            $file = $document['content'];
            $fileName = $document['name'];
        }

        // Optional email copy. $file is raw bytes when either the
        // patient-document branch above set it from Document::get_data
        // ($isDocuments) or the caller indicated the payload is already
        // content ($isContent). The staged-upload branch left $file
        // pointing at a plaintext path, so the else branch in
        // mailUploadedDocument sends it directly.
        $emailPath = null;
        if ($hasEmail && $smtpEnabled) {
            $payloadIsContent = $isDocuments || !empty($isContent);
            $emailPath = FaxMailer::mailUploadedDocument(
                $email,
                '',
                $file,
                $user,
                $payloadIsContent,
            );
        }

        try {
            $fax = $this->client->etherFaxSend(
                $phone,
                $file,
                null,
                $facility,
                $csid,
                $tag,
                $isDocuments,
                $fileName
            );
            if (!property_exists($fax, 'FaxResult')) {
                return 'Error: ' . json_encode(xlt('Unable to send fax (no response)'));
            }
            $status = $fax;
            $result = FaxResult::fromApi($fax->FaxResult);
            // If InProgress, poll for a short time to catch early failure/success,
            // but do NOT block indefinitely.
            if (!empty($fax->JobId) && $result === FaxResult::IN_PROGRESS) {
                $jobId = $fax->JobId;
                $maxSeconds = 15; // keep short to avoid blocking request
                $deadline = time() + $maxSeconds;
                $sleep = 2;
                $maxSleep = 8;
                $nullCount = 0;
                while (time() < $deadline) {
                    $polled = $this->client->getFaxStatus($jobId);
                    $http = (int)($this->client->getHttpCode() ?? 0);
                    if (!empty($polled) && isset($polled->FaxResult)) {
                        $status = $polled;
                        $result = FaxResult::fromApi($polled->FaxResult);
                        $nullCount = 0;
                        if ($result !== FaxResult::IN_PROGRESS) {
                            break;
                        }
                    } else {
                        // If HTTP was a hard failure (4xx/5xx), stop
                        $nullCount++;
                        if ($http >= 400) {
                            break;
                        }
                        if ($nullCount >= 3) {
                            break;
                        }
                    }
                    sleep($sleep);
                    $sleep = min($sleep + 2, $maxSleep);
                }
            }
            // Always store sent fax in queue for tracking (even if still InProgress)
            // Use JobId from initial response if polling didn't return a JobId
            if (!empty($fax->JobId)) {
                $status->JobId ??= $fax->JobId;
                // Preserve the FaxImage from initial response (status response may not include it)
                if (!empty($fax->FaxImage)) {
                    $status->FaxImage = $fax->FaxImage;
                }
                $this->recordSentFax($status, $phone, $csid, is_string($tag) ? $tag : '', $fileName);
            }
        } catch (\Throwable $e) {
            error_log('EtherFaxActions: ' . $e->getMessage());
            return xlt('Error: fax operation failed');
        } finally {
            $this->uploadStaging->removeStagedArtifacts(
                $stagedPath,
                $plainStagePath,
                $emailPath
            );
        }
        $resultName = $result?->label();
        // InProgress (queued for tracking) and Success are not errors.
        if ($result === FaxResult::IN_PROGRESS || $result === FaxResult::SUCCESS) {
            return json_encode($resultName);
        }
        // Everything else => Error (include mapped name)
        return 'Error: ' . json_encode($resultName);
    }

    public function authenticate($acl = ['patients', 'appt']): int
    {
        if (empty($this->credentials)) {
            $this->credentials = $this->getCredentials();
        }

        if (!$this->client->getFaxAccount()) {
            return 0;
        }

        self::$timeZone = $this->client->getFaxAccount()->TimeZone ?? null;

        return $this->verifyAcl($acl[0], $acl[1]);
    }

    public function validatePhone($n): bool
    {
        return preg_match("/^\+[1-9]\d{10,14}$/", (string)$n);
    }

    /**
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function forwardFax(): string
    {
        $jobId = $this->getRequest('docid');
        $email = $this->getRequest('email');
        $faxNumber = $this->formatPhone($this->getRequest('phone', ''));
        $hasEmail = $this->validEmail($email);
        $smtpEnabled = !empty(OEGlobalsBag::getInstance()->getString('SMTP_HOST') ?? null);
        $user = $this::getLoggedInUser();
        $facility = substr((string)$user['facility'], 0, 20);
        $csid = $this->formatPhone($this->credentials['phone']);
        $tag = xlt("Forwarded");
        $statusMsg = xlt("Forwarding Requests") . "<br />";

        if (!$hasEmail && empty($faxNumber)) {
            return js_escape(xlt("Error: Nothing to forward. Try again."));
        }

        $fax = $this->fetchFaxFromQueue($jobId);
        if (empty($fax)) {
            return js_escape('Error: ' . xlt("Fax fetch failed."));
        }

        $content = $fax->FaxImage;
        $c_header = (string)$fax->DocumentParams->Type;
        $stagedPath = $this->uploadStaging->stageInternalPayload(
            $this->baseDir,
            \OpenEMR\Common\Utils\LenientBase64::decode((string)$content),
            (string)$jobId,
            $c_header
        );
        if ($stagedPath === '') {
            return js_escape('Error: ' . xlt('Failed to stage fax payload for forwarding'));
        }

        $plainPath = null;
        try {
            $plainPath = $this->uploadStaging->decryptStagedToTemp($stagedPath);
            if ($plainPath === null) {
                return js_escape('Error: ' . xlt('Failed to prepare fax payload for forwarding'));
            }

            if ($hasEmail && $smtpEnabled && is_string($email)) {
                $statusMsg .= FaxMailer::send($email, (string)$this->getRequest('comments'), $plainPath, $user) . "<br />";
            }

            if ($faxNumber) {
                try {
                    $params = $fax instanceof \stdClass ? ($fax->DocumentParams ?? null) : null;
                    $fileName = $params instanceof \stdClass && is_string($params->Name ?? null) ? $params->Name : '';
                    $sent = $this->client->etherFaxSend($faxNumber, $plainPath, null, $facility, $csid, $tag, false);
                    $fax = $sent;
                    $sendResult = FaxResult::fromApi($sent->FaxResult);
                    if ($sendResult === FaxResult::IN_PROGRESS && is_string($sent->JobId)) {
                        // Report a finished fax from the status that finished it.
                        $fax = $this->waitForForwardedFax($sent->JobId) ?? $sent;
                        $sendResult = FaxResult::fromApi($fax->FaxResult);
                    }
                    // Record the forward in the sent list, as sendFax() does, so an
                    // outcome the poll didn't reach still shows up there.
                    if (is_string($sent->JobId) && $sent->JobId !== '') {
                        $fax->JobId ??= $sent->JobId;
                        $fax->FaxImage ??= $sent->FaxImage;
                        $this->recordSentFax($fax, $faxNumber, $csid, $tag, $fileName, FaxUploadStaging::mediaType($c_header));
                    }
                    if ($sendResult === FaxResult::IN_PROGRESS) {
                        $statusMsg .= xlt("Fax forward is still in progress to") . ' ' . text($faxNumber) . "<br />";
                    } elseif ($sendResult === FaxResult::SUCCESS) {
                        $statusMsg .= xlt("Successfully forwarded fax to") . ' ' . text($faxNumber) . "<br />";
                    } else {
                        // Keep the email outcome in the reply, so the user does not resend it.
                        // The dialog renders the reply as HTML, so escape EtherFax's text.
                        $message = is_string($fax->Message) ? $fax->Message : '';
                        return js_escape($statusMsg . 'Error: ' . text(trim($message . ' ' . $sendResult?->label())));
                    }
                } catch (\Throwable $e) {
                    error_log('EtherFaxActions: ' . $e->getMessage());
                    return js_escape($statusMsg . 'Error: ' . xlt('fax operation failed'));
                }
            }
        } finally {
            $this->uploadStaging->removeStagedArtifacts($stagedPath, $plainPath);
        }

        return js_escape($statusMsg);
    }

    /**
     * Poll a forwarded fax that EtherFax accepted as in progress, and return
     * the status that ends it. Return null when the fax is still in progress
     * after the last poll, or its status can't be read.
     *
     * Each status request can take up to EtherFaxClient::DEFAULT_TIMEOUT, so
     * the worst case is FORWARD_POLL_ATTEMPTS * (FORWARD_POLL_SECONDS +
     * DEFAULT_TIMEOUT) seconds, about 105.
     */
    protected function waitForForwardedFax(string $jobId): ?FaxStatus
    {
        for ($attempt = 1; $attempt <= self::FORWARD_POLL_ATTEMPTS; $attempt++) {
            $this->pauseBeforePoll(self::FORWARD_POLL_SECONDS);
            $status = $this->client->getFaxStatus($jobId);
            if (!$status instanceof FaxStatus) {
                return null;
            }
            if (FaxResult::fromApi($status->FaxResult) !== FaxResult::IN_PROGRESS) {
                return $status;
            }
        }
        return null;
    }

    protected function pauseBeforePoll(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Rest Endpoint
     */
    public function getPending(): string
    {
        if (!$this->authenticate()) {
            return json_encode(['success' => false, 'message' => $this->authErrorDefault]);
        }

        $this->pollAndInsertAllPendingFax();
        $dateFrom = date("Y-m-d H:i:s", strtotime($this->getRequest('datefrom') . 'T00:00:01'));
        $dateTo = date("Y-m-d H:i:s", strtotime($this->getRequest('dateto') . 'T23:59:59'));
        $faxStore = $this->fetchFaxQueue($dateFrom, $dateTo, false);

        $responseMsg = [0 => '', 1 => '', 2 => xlt('Not Implemented')];

        foreach ($faxStore as $faxDetails) {
            $id = $faxDetails->JobId;
            $record_id = $faxDetails->RecordId;
            $faxDate = strtotime(($faxDetails->ReceivedOn ?? '') . ' UTC');
            $formattedDate = date('M j, Y g:i:sa T', $faxDate);
            $docLen = round($faxDetails->DocumentParams->Length / 1000, 2) . "KB";
            $transaction = 0;
            if (!empty($faxDetails->SentOn ?? null)) {
                $transaction = 1;
                $faxDate = strtotime($faxDetails->SentOn . ' UTC');
                $formattedDate = date('M j, Y g:i:sa T', $faxDate);
            }
            $transactionType = $this->getTransactionTypeWord($transaction);

            $recognizeResult = $faxDetails->AnalyzeFormResult->AnalyzeResult->DocumentResults ?? [];
            $form = $this->generateFaxForm($id, $recognizeResult);

            $pid_assumed = $this->getAssumedPatientId($recognizeResult);

            $actionLinks = $this->generateActionLinks($id, $record_id, $pid_assumed);
            $detailLink = $this->generateDetailLink($id, $recognizeResult);

            if ($transaction == 0) {
                $faxRow = "<tr>
                <td>" . text($formattedDate) . "</td>
                <td>" . text($faxDetails->CallingNumber) . "</td>
                <td>" . text($faxDetails->RemoteId) . "</td>
                <td>" . text($faxDetails->CalledNumber) . "</td>
                <td>" . text($faxDetails->PagesReceived) . "</td>
                <td>" . text($docLen) . "</td>
                <td>" . text($transactionType) . "</td>
                <td class='text-left'>" . $detailLink . "</td>
                <td class='text-center'>" . text($pid_assumed) . "</td>
                <td class='text-left'>" . $actionLinks . "</td>
                <td class='text-center'><input type='checkbox' class='delete-fax-checkbox' value='" . attr($id) . "'></td></tr>";
            } else {
                $faxRow = "<tr>
                <td>" . text($formattedDate) . "</td>
                <td>" . text($faxDetails->CallingNumber) . "</td>
                <td>" . text($faxDetails->RemoteId) . "</td>
                <td>" . text($faxDetails->CalledNumber) . "</td>
                <td>" . text($faxDetails->PagesDelivered) . "</td>
                <td>" . text($faxDetails->DocumentParams->Name ?? '') . "</td>
                <td>" . text($transactionType) . "</td>
                <td class='text-left'>" . $actionLinks . "</td>
                <td class='text-center'><input type='checkbox' class='delete-fax-checkbox' value='" . attr($id) . "'></td></tr>";
            }
            $responseMsg[$transaction] .= $faxRow . $form;
        }

        if (empty($responseMsg[0])) {
            $responseMsg[0] = xlt("Currently inbox is empty.");
        }

        echo json_encode($responseMsg);
        exit();
    }

    private function getTransactionTypeWord(int $transactionType): string
    {
        $transactionTypes = [
            '0' => xlt('Received'),
            '1' => xlt('Sent'),
            '2' => xlt('Forwarded'),
            '3' => xlt('Failed')
            // Add more as needed
        ];

        return $transactionTypes[$transactionType] ?? xlt('Unknown');
    }

    private function getAssumedPatientId($recognized)
    {
        foreach ($recognized as $r) {
            $parse = $this->parseValidators($r->Fields) ?? [];
            return sqlQuery(
                "SELECT pid FROM patient_data WHERE fname = ? AND lname = ? AND DOB = ?",
                [$parse['fname'] ?? '', $parse['lname'] ?? '', date("Y-m-d", strtotime($parse['DOB'] ?? ''))]
            )['pid'] ?? 'No';
        }
        return 'No';
    }

    private function generateFaxForm($id, $recognized): string
    {
        if (empty($recognized)) {
            return '';
        }

        $form = "<tr id='" . attr($id) . "' class='d-none collapse-all'><td colspan='12'><div class='container table-responsive'><table class='table table-sm table-bordered table-dark'>";
        $form .= "<thead><tr><th>" . xlt("Parameter") . "</th><th>" . xlt("Value") . "</th><th>" . xlt("Confidence") . "</th></tr></thead><tbody>";

        foreach ($recognized as $r) {
            foreach ($r->Fields as $field) {
                if ($field->Text == 'unselected' || empty($field->Text)) {
                    continue;
                }

                $form .= "<tr><td>" . text(str_replace(" - ", "-", $field->Name)) . "</td><td>" . text($field->Text) . "</td><td>" . text($field->Confidence * 100) . "</td></tr>";
            }
        }

        $form .= "</tbody></table></div></td></tr>";
        return $form;
    }

    private function generateActionLinks($id, $record_id, $pid_assumed): string
    {
        return "<a role='button' href='#' onclick=\"createPatient(event, " . attr_js($id) . ", " . attr_js($record_id) . ", " . attr_js(json_encode([])) . ")\">
                <i class='fa fa-chart-simple mr-2' title='" . xla("Chart fax or Create patient and chart fax to documents.") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"notifyUser(event, " . attr_js($id) . ", " . attr_js($record_id) . ", " . attr_js($pid_assumed) . ")\">
                <i class='fa fa-paper-plane mr-2' title='" . xla("Notify a user and attach this fax to message.") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js($id) . ", 'true')\">
                <i class='fa fa-file-download mr-2' title='" . xla("Download and delete fax") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js($id) . ", 'false')\">
                <i class='fa fa-file-pdf mr-2' title='" . xla("View fax document") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js($id) . ", 'false', 'true')\">
                <i class='text-danger fa fa-trash mr-2' title='" . xla("Delete this fax document") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"forwardFax(event, " . attr_js($id) . ")\">
                <i class='fa fa-forward mr-2' title='" . xla("Forward fax to new fax recipient or email attachment.") . "'></i>
            </a>";
    }

    private function generateDetailLink($id, $recognized): string
    {
        $showFlag = count($recognized);
        return $showFlag ? "<a role='button' href='#' class='btn btn-link fa fa-eye' onclick='toggleDetail(\"#" . text($id) . "\")'></a>" . text($showFlag) . ' ' . xlt("Items") : '';
    }

    /**
     * @throws Exception
     */
    public function viewFax(): string
    {
        if ($this->authenticate() !== 1) {
            return json_encode(['success' => false, 'message' => $this->authErrorDefault]);
        }

        $docId = $this->getRequest('docid');
        // A queue row id or an etherFax job id; either way it becomes part of
        // the saved file name, so it may hold nothing that changes the path.
        if (!is_string($docId) || !ctype_alnum(str_replace('-', '', $docId))) {
            return Json::encode(['error' => xlt('Fax not found')]);
        }
        $isDownload = $this->getRequest('download') == 'true';
        $isDelete = $this->getRequest('delete');

        try {
            $apiResponse = is_numeric($docId) ? $this->fetchFaxFromQueue(null, $docId) : $this->fetchFaxFromQueue($docId);
        } catch (\Throwable $e) {
            error_log('EtherFaxActions: ' . $e->getMessage());
            return 'Error: ' . xlt('Could not retrieve fax');
        }
        if (!$apiResponse instanceof \stdClass) {
            return Json::encode(['error' => xlt('Fax not found')]);
        }

        if ($isDelete && !empty($apiResponse->JobId)) {
            $this->setFaxDeleted($apiResponse->JobId);
            return json_encode('success');
        }

        $faxImage = $apiResponse->FaxImage;
        $c_header = $apiResponse->DocumentParams->Type;

        if ($c_header == 'image/tiff' || $c_header == 'image/tif') {
            // imagick if installed
            $formattedImage = $this->formatFax($faxImage);
            $c_header = $formattedImage ? 'application/pdf' : 'image/tiff';
            $faxImage = $formattedImage ?: $faxImage;
        }

        $dataUrl = $c_header == 'application/pdf' ? 'data:application/pdf;base64,' . $faxImage : ($c_header == 'image/tiff' ? 'data:image/tiff;base64,' . $faxImage : 'data:text/plain,' . $faxImage);

        if ($isDownload) {
            $faxStoreDir = $this->baseDir;
            if (!is_dir($faxStoreDir) && !mkdir($faxStoreDir, 0700, true)) {
                throw new Exception(sprintf('Directory "%s" was not created', $faxStoreDir));
            }
            chmod($faxStoreDir, 0700);

            $file_name = "{$faxStoreDir}/Fax_{$docId}" . ($c_header == 'application/pdf' ? '.pdf' : ($c_header == 'image/tiff' ? '.tiff' : '.txt'));
            // Write encrypted-at-rest; disposeDocument's download branch
            // decrypts via FaxUploadStaging::decryptFileBytes when streaming
            // the file to the browser.
            file_put_contents($file_name, $this->crypto->encryptForFilesystem(\OpenEMR\Common\Utils\LenientBase64::decode((string)$faxImage)));
            $this->setSession('where', $file_name);
            $this->setFaxDeleted($apiResponse->JobId);

            return json_encode(['base64' => $faxImage, 'mime' => $c_header, 'path' => $file_name]);
        }

        return json_encode(['base64' => $faxImage, 'mime' => $c_header]);
    }

    /**
     * @throws Exception
     */
    public function formatFax($encodedFax): string
    {
        $control = new HandleImageService();
        $formatted_document = $control->convertImageToPdf($encodedFax, '');

        return $formatted_document ? base64_encode($formatted_document) : false;
    }

    public function getUser(): string
    {
        $id = $this->getRequest('uid');
        $result = sqlStatement("SELECT * FROM users WHERE id = ?", [$id]);
        $user = sqlFetchArray($result);

        return json_encode([$user['fname'], $user['lname'], $user['fax'], $user['facility'], $user['email']]);
    }

    public function getNotificationLog(): string
    {
        $fromDate = $this->getRequest('datefrom');
        $toDate = $this->getRequest('dateto');

        try {
            $query = "SELECT * FROM notification_log WHERE dSentDateTime > ? AND dSentDateTime < ?";
            $result = sqlStatement($query, [$fromDate, $toDate]);
            $rows = sqlFetchArray($result);
            $responseMsgs = '';

            foreach ($rows as $row) {
                $adate = $row['pc_eventDate'] . '::' . $row['pc_startTime'];
                $pinfo = str_replace("|||", " ", $row['patient_info']);
                $responseMsgs .= "<tr><td>" . text($row["pc_eid"]) . "</td><td>" . text($row["dSentDateTime"]) . "</td><td>" . text($adate) . "</td><td>" . text($pinfo) . "</td><td>" . text($row["message"]) . "</td></tr>";
            }
        } catch (\Throwable $e) {
            error_log('EtherFaxActions: ' . $e->getMessage());
            return 'Error: ' . xlt('fax operation failed') . PHP_EOL;
        }

        return $responseMsgs;
    }

    public function getCallLogs(): string
    {
        return xlt('Not Implemented');
    }

    public function insertFaxQueue($faxDetails): int
    {
        $account = $this->credentials['account'];
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uid = (int)($session->get('authUserID') ?? 0);
        $jobId = (string)($faxDetails->JobId ?? '');
        $to = (string)($faxDetails->CalledNumber ?? '');
        $from = (string)($faxDetails->CallingNumber ?? '');
        $received = date('Y-m-d H:i:s', strtotime(($faxDetails->ReceivedOn ?? '') . ' UTC'));
        $docType = (string)($faxDetails->DocumentParams->Type ?? '');
        $details_encoded = json_encode($faxDetails);
        if ($details_encoded === false) {
            $details_encoded = '{}';
        }

        $sql = <<<SQL
INSERT INTO `oe_faxsms_queue`
    (`id`, `uid`, `account`, `job_id`, `date`, `receive_date`, `calling_number`, `called_number`, `mime`, `details_json`)
VALUES
    (NULL, ?, ?, ?, CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?)
ON DUPLICATE KEY UPDATE
    `id` = LAST_INSERT_ID(`id`),
    `uid` = VALUES(`uid`),
    `receive_date` = VALUES(`receive_date`),
    `calling_number` = VALUES(`calling_number`),
    `called_number` = VALUES(`called_number`),
    `mime` = VALUES(`mime`),
    `details_json` = VALUES(`details_json`)
SQL;

        return (int)sqlInsert($sql, [
            $uid,
            $account,
            $jobId,
            $received,
            $from,
            $to,
            $docType,
            $details_encoded
        ]);
    }

    /**
     * Insert a sent fax into the queue for status tracking.
     * TransactionType 0 = Received, 1 = Sent
     *
     * @param object $faxStatus  The FaxStatus object returned from sendFax
     * @param string $dialNumber The destination fax number
     * @param string $callerId   The sender's caller ID
     * @param string $tag        Optional tag for the fax
     * @param string $fileName   Original filename
     * @param string $mimeType   The MIME type of the fax image
     * @return int The inserted record ID
     * @throws SqlQueryException when the insert fails
     */
    public function insertSentFaxQueue($faxStatus, string $dialNumber, string $callerId, string $tag = '', string $fileName = '', string $mimeType = 'application/pdf'): int
    {
        $account = $this->credentials['account'];
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uid = $session->get('authUserID');
        $jobId = $faxStatus->JobId;

        // Build a details object similar to received faxes but for sent
        $details = new \stdClass();
        $details->JobId = $jobId;
        $details->TransactionType = 1; // 1 = Sent
        $details->CalledNumber = $dialNumber;
        $details->CallingNumber = $callerId;
        $details->Tag = $tag;
        $details->FaxResult = $faxStatus->FaxResult ?? FaxResult::IN_PROGRESS->value;
        $details->FaxResultText = FaxResult::fromApi($details->FaxResult)?->label();
        $details->SentOn = date('c'); // ISO 8601 format
        $details->CompletedOn = $faxStatus->CompletedOn ?? '';
        $details->PagesDelivered = $faxStatus->PagesDelivered ?? 0;
        $details->RemoteId = $faxStatus->RemoteId ?? '';
        $details->FaxImage = $faxStatus->FaxImage ?? '';
        // DocumentParams for consistency
        $details->DocumentParams = new \stdClass();
        $details->DocumentParams->Name = $fileName;
        $details->DocumentParams->Type = $mimeType;
        $details->DocumentParams->Length = strlen($details->FaxImage);

        $details_encoded = json_encode($details);
        $sentDate = date('Y-m-d H:i:s');

        // direction defaults to 'inbound', so a sent fax must say so.
        $sql = <<<'SQL'
            INSERT INTO `oe_faxsms_queue` (
                `id`,
                `uid`,
                `account`,
                `job_id`,
                `date`,
                `receive_date`,
                `calling_number`,
                `called_number`,
                `mime`,
                `details_json`,
                `direction`
            )
            VALUES (NULL, ?, ?, ?, CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?, 'outbound')
            SQL;

        return QueryUtils::sqlInsert($sql, [$uid, $account, $jobId, $sentDate, $callerId, $dialNumber, $mimeType, $details_encoded]);
    }

    /**
     * Record a fax EtherFax accepted in the sent list. The fax has already
     * gone out, so a failed insert is logged and the request carries on to
     * report the send and clean up its files. With SQL auditing on, the
     * audit row is written through Doctrine DBAL inside the same insert, so
     * its failure arrives as a DBAL exception.
     */
    private function recordSentFax(FaxStatus $status, string $dialNumber, string $callerId, string $tag, string $fileName, string $mimeType = 'application/pdf'): void
    {
        try {
            $this->insertSentFaxQueue($status, $dialNumber, $callerId, $tag, $fileName, $mimeType);
        } catch (SqlQueryException | DBALException $e) {
            ServiceContainer::getLogger()->error('EtherFaxActions: failed to record sent fax', ['jobId' => $status->JobId, 'exception' => $e]);
        }
    }

    /**
     * @param bool $pollForNew
     */
    public function fetchFaxQueue($start, $end, $pollForNew = false): array
    {
        if ($pollForNew) {
            $this->pollAndInsertAllPendingFax();
        }

        $rows = [];

        $sql = <<< 'QUERY'
            SELECT
                `id`,
                CASE
                    WHEN JSON_VALID(`details_json`)
                        THEN JSON_REMOVE(`details_json`, '$.FaxImage')
                    ELSE `details_json`
                END AS `details_json`,
                `receive_date`
            FROM `oe_faxsms_queue`
            WHERE `deleted` = '0'
              AND (`receive_date` > ? AND `receive_date` < ?)
            QUERY;

        $result = sqlStatement($sql, [$start, $end]);
        while ($row = sqlFetchArray($result)) {
            $detail = json_decode((string)$row['details_json']);
            if (json_last_error()) {
                continue;
            }

            $detail->RecordId = $row['id'];
            $rows[] = $detail;
        }

        return $rows;
    }

    public function fetchFaxFromQueue($jobId, $id = null): mixed
    {
        $row = $jobId ? sqlQuery("SELECT `id`, `details_json` FROM `oe_faxsms_queue` WHERE `job_id` = ? AND `deleted` = '0' ORDER BY `date` DESC LIMIT 1", [$jobId]) : sqlQuery("SELECT `id`, `details_json` FROM `oe_faxsms_queue` WHERE `id` = ? AND `deleted` = '0' ORDER BY `date` DESC LIMIT 1", [$id]);
        if (empty($row)) {
            error_log("Fax not found or corrupt: " . text($jobId));
            return [];
        }
        $detail = json_decode((string)$row['details_json']);
        $detail->RecordId = $row['id'] ?? 0;

        return $detail;
    }

    /**
     * Received faxes still in the local queue (not deleted). Sent faxes
     * share the table and are left out.
     */
    public function fetchQueueCount(): int
    {
        return (int)sqlQuery("SELECT COUNT(id) as count FROM `oe_faxsms_queue` WHERE deleted = 0 AND direction = 'inbound'")['count'] ?? 0;
    }

    public function setFaxDeleted($jobId): bool
    {
        return sqlQuery("UPDATE `oe_faxsms_queue` SET `deleted` = '1' WHERE `job_id` = ?", [$jobId]);
    }

    public function chartDocument(): string
    {
        $pid = $this->getRequest('pid');
        $docId = $this->getRequest('docid') ?? $this->getRequest('docId');
        $fileName = $this->getRequest('file_name');

        return $this->chartFaxDocument($pid, $docId, $fileName);
    }

    public function chartFaxDocument($pid, $docId, $fileName = null): string
    {
        $catid = sqlQuery("SELECT id FROM `categories` WHERE `name` = 'FAX'")['id'] ?? sqlQuery("SELECT id FROM `categories` WHERE `name` = 'Medical Record'")['id'];
        $fax = $this->fetchFaxFromQueue($docId);
        $mime = $fax->DocumentParams->Type;
        $ext = $mime == 'application/pdf' ? '.pdf' : ($mime == 'image/tiff' || $mime == 'image/tif' ? '.tiff' : '.txt');
        $fileName ??= xlt("fax") . '_' . text($docId) . $ext;
        $content = \OpenEMR\Common\Utils\LenientBase64::decode((string)$fax->FaxImage);
        $document = new Document();

        $result = $document->createDocument($pid, $catid, $fileName, $mime, $content);

        return $result ? xlt("Error: Failed to save document. Category Fax") : xlt("Chart Success");
    }

    /**
     * @return string[]
     */
    public function parseValidators($source): array
    {
        $rtn = ['fname' => '', 'lname' => '', 'DOB' => '', 'sex' => ''];
        $val = [
            'fname' => ["First Name", "first", "Patient.name", "Patient.given"],
            'lname' => ["Last Name", "last", "Patient.name", "Patient.family"],
            'DOB' => ["dob", "Date of Birth", "Birth", "Birthdate", "Patient.birthDate"],
            'sex' => ["gender", "sex", "male", "female", "Sexual Orientation", "Patient.gender"]
        ];

        foreach ($source as $src) {
            foreach ($val as $k => $v) {
                foreach ($v as $s) {
                    if (stripos((string)$src->Name, $s) !== false) {
                        if ($k === "sex") {
                            $src->Text = ucfirst((string)$src->Text);
                            $src->Text = stripos((string)$src->Name, 'Male') !== false ? 'Male' : (stripos((string)$src->Name, 'Female') !== false ? 'Female' : ($src->Text === 'M' ? 'Male' : ($src->Text === 'F' ? 'Female' : $src->Text)));
                        }
                        $rtn[$k] = $src->Text;
                    }
                }
            }
        }

        return $rtn;
    }

    /**
     * @return void
     */
    protected function index()
    {
        $this->openRequestedPatient();
    }
}
