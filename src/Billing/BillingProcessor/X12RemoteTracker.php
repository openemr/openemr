<?php

/**
 * Model that provides tracking information for a run of claim processing using
 * the billing manager. Each run is saved as an entry in the billing_tracker_batch
 * table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor;

use League\Flysystem\FilesystemException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\BaseService;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;
use phpseclib3\Net\SFTP;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

class X12RemoteTracker extends BaseService
{
    const STATUS_WAITING = 'waiting';
    const STATUS_PARAMETER_ERROR = 'parameter-error';
    const STATUS_CLAIM_FILE_ERROR = 'claim-file-error';
    const STATUS_LOGIN_ERROR = 'login-error';
    const STATUS_CHDIR_ERROR = 'chdir-error';
    const STATUS_IN_PROGRESS = 'in-progress';
    const STATUS_UPLOAD_ERRROR = 'upload-error';
    const STATUS_SUCCESS = 'success';
    /** Not sent by this row, and dealt with another way: see X12RemoteTrackerActions. */
    const STATUS_RESOLVED = 'resolved';

    const TABLE_NAME = 'x12_remote_tracker';

    /** The port an SFTP server listens on; used when a partner's SFTP Port is left empty. */
    public const DEFAULT_SFTP_PORT = 22;

    /**
     * The SFTP settings a partner must have, with their labels. The port is not
     * one of them: see sftpPort().
     *
     * @var array<string, string>
     */
    protected static $x12_partner_field_keys = [
        'x12_sftp_host' => 'X12 SFTP Host',
        'x12_sftp_login' => 'X12 SFTP Login',
        'x12_sftp_pass' => 'X12 SFTP Password',
        'x12_sftp_remote_dir' => 'X12 SFTP Remote Dir',
    ];

    const SELECT = "SELECT R.id, R.x12_filename, R.status, R.messages, R.claims, R.created_at, R.updated_at,
       P.name, P.id AS x12_partner_id, P.x12_sftp_host, P.x12_sftp_port, P.x12_sftp_login, P.x12_sftp_pass,
       P.x12_sftp_remote_dir, P.x12_sftp_local_dir FROM x12_remote_tracker R";

    protected $validationMessages = [];

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    public static function sftpSendWaitingFiles()
    {
        $remoteTracker = new X12RemoteTracker();
        $x12_remotes = $remoteTracker->fetchByStatus(self::STATUS_WAITING);
        $cryptoGen = ServiceContainer::getCrypto();
        $sendLock = new X12RemoteSendLock();
        foreach ($x12_remotes ?? [] as $x12_remote) {
            if (!is_array($x12_remote)) {
                continue;
            }
            // Every write this run makes to the file happens while it holds the file's send lock.
            $remoteTracker->sendUnderLock(
                $sendLock,
                $x12_remote,
                static fn(array $taken): array => self::sendTakenFile($remoteTracker, $taken, $cryptoGen)
            );
        }
    }

    /**
     * Send one file this run holds the send lock of, and return the tracker row
     * with the outcome for sendUnderLock() to record: sent, or the error that
     * stopped it with its messages added.
     *
     * @param array<mixed> $x12_remote The tracker row joined to its x12_partners row, messages as a list
     * @return array<mixed>
     */
    private static function sendTakenFile(X12RemoteTracker $remoteTracker, array $x12_remote, CryptoInterface $cryptoGen): array
    {
        // sendUnderLock() hands over the stored messages as a list; this keeps that type known here.
        $x12_remote['messages'] = X12RemoteTrackerActions::decodeMessages($x12_remote['messages'] ?? null);

        // Make sure required parameters are filled in on the X12 partner form, otherwise, log a message
        if (false === $remoteTracker->validateSFTPCredentials($x12_remote)) {
            // there was a problem: the caller records these messages
            $x12_remote['status'] = self::STATUS_PARAMETER_ERROR;
            $x12_remote['messages'] = array_merge($x12_remote['messages'], $remoteTracker->validationMessages);
            return $x12_remote;
        }

        // Read claim file from shared storage first, falling back to partner/local edi dirs
        $filename = is_string($x12_remote['x12_filename'] ?? null) ? $x12_remote['x12_filename'] : '';
        $claim_file_contents = self::readClaimFileContents($x12_remote);
        if ($claim_file_contents === null) {
            $x12_remote['status'] = self::STATUS_CLAIM_FILE_ERROR;
            $x12_remote['messages'][] = "Could not open local claim file: `$filename`";
            return $x12_remote;
        }

        // Attempt to login. See SftpConnector for why a thrown exception
        // and a false return are handled differently.
        $sftpHost = $x12_remote['x12_sftp_host'];
        $sftpPort = $x12_remote['x12_sftp_port'];
        $sftpLogin = $x12_remote['x12_sftp_login'];
        $decrypted_password = $cryptoGen->decryptFromDatabase(is_string($x12_remote['x12_sftp_pass']) ? $x12_remote['x12_sftp_pass'] : null);
        $connector = new SftpConnector(logger: ServiceContainer::getLogger());
        $sftp = $connector->connect(
            is_string($sftpHost) ? $sftpHost : '',
            // A port that is not a port number was reported above and never gets here.
            self::sftpPort($sftpPort) ?? self::DEFAULT_SFTP_PORT,
            is_string($sftpLogin) ? $sftpLogin : '',
            $decrypted_password
        );
        if ($sftp === null || $connector->credentialsRejected()) {
            if ($sftp === null) {
                $loginFailure = sprintf(
                    'Could not connect to the SFTP host after %d attempts. See the server log for details.',
                    $connector->getAttempts()
                );
                $loginDetails = [];
            } else {
                $loginFailure = "Invalid Username or Password.";
                $loginDetails = $sftp->getSFTPErrors();
            }
            $x12_remote['status'] = self::STATUS_LOGIN_ERROR;
            $x12_remote['messages'][] = $loginFailure;
            $x12_remote['messages'] = array_merge($x12_remote['messages'], $loginDetails);
            return $x12_remote;
        }

        if (false === $sftp->chdir($x12_remote['x12_sftp_remote_dir'])) {
            $x12_remote['status'] = self::STATUS_CHDIR_ERROR;
            $x12_remote['messages'][] = "Could not change to SFTP remote DIR.";
            $x12_remote['messages'] = array_merge($x12_remote['messages'], $sftp->getSFTPErrors());
            return $x12_remote;
        }

        // Change status from waiting to in-progress
        $x12_remote['status'] = self::STATUS_IN_PROGRESS;
        $remoteTracker->update($x12_remote);

        try {
            // Upload the file; the caller records the outcome
            return self::uploadClaimFile($sftp, $x12_remote, $claim_file_contents);
        } finally {
            // Disconnect from the remote server
            $sftp->disconnect();
        }
    }

    /**
     * Read a tracked claim file's contents from shared site storage (edi/ under
     * Location::Documents) first, falling back to the partner's local directory
     * or the site's documents/edi directory for legacy files.
     *
     * @param array<mixed> $x12_remote A tracker row joined to its x12_partners row
     */
    public static function readClaimFileContents(array $x12_remote, ?ManagerInterface $storageManager = null): ?string
    {
        $filename = is_string($x12_remote['x12_filename'] ?? null) ? $x12_remote['x12_filename'] : '';
        if ($filename === '') {
            return null;
        }

        try {
            $filesystem = ($storageManager ?? ServiceContainer::getStorageManager())->getStorage(Location::Documents);
            $storagePath = 'edi/' . $filename;
            if ($filesystem->fileExists($storagePath)) {
                return $filesystem->read($storagePath);
            }
        } catch (FilesystemException $e) {
            ServiceContainer::getLogger()->warning(
                'Failed reading claim file from shared storage; falling back to local filesystem',
                ['filename' => $filename, 'exception' => $e]
            );
        }

        $claim_file = self::localClaimFile($x12_remote);
        try {
            return (new Filesystem())->readFile($claim_file);
        } catch (IOException) {
            return null;
        }
    }

    /**
     * Where a tracked claim file is: the partner's local directory, or the
     * site's edi directory when it isn't there.
     *
     * @param array<mixed> $x12_remote A tracker row joined to its x12_partners row
     */
    public static function localClaimFile(array $x12_remote): string
    {
        $directory = $x12_remote['x12_sftp_local_dir'] ?? null;
        $filename = $x12_remote['x12_filename'] ?? null;
        $filename = is_string($filename) ? $filename : '';
        if (is_string($directory) && $directory !== '') {
            $partnerFile = BillingClaimBatch::directoryPrefix($directory) . $filename;
            if (file_exists($partnerFile)) {
                return $partnerFile;
            }
        }
        return OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . '/documents/edi/' . $filename;
    }

    /**
     * Send one waiting file while holding its send lock, and record the outcome
     * the send returns. The lock is held from before anything is written to the
     * row until after the outcome is stored, so the file cannot be marked as
     * resolved in between (see X12RemoteTrackerActions::resolve()), and a run
     * that read the row earlier cannot write over what another run did to it.
     *
     * @param array<mixed> $x12_remote The tracker row as this run read it
     * @param \Closure(array<mixed>): array<mixed> $send Sends the file and returns the row with the outcome
     * @return bool false when the file was left alone: another run holds it, or it is no longer waiting
     */
    public function sendUnderLock(X12RemoteSendLock $sendLock, array $x12_remote, \Closure $send): bool
    {
        $id = $x12_remote['id'] ?? null;
        if (!is_numeric($id)) {
            return false;
        }
        $id = (int) $id;
        if (!$sendLock->acquire($id)) {
            return false;
        }
        try {
            // The row was read before the lock was taken. Another run may have sent it since, or
            // it may have failed and been queued again, with messages this run has not seen.
            $current = QueryUtils::fetchRecords('SELECT `status`, `messages` FROM `x12_remote_tracker` WHERE `id` = ?', [$id])[0] ?? null;
            if (!is_array($current) || ($current['status'] ?? null) !== self::STATUS_WAITING) {
                return false;
            }
            $x12_remote['messages'] = X12RemoteTrackerActions::decodeMessages($current['messages'] ?? null);
            $this->update($send($x12_remote));
            return true;
        } finally {
            $sendLock->release($id);
        }
    }

    /**
     * Upload a claim file and return the tracker row with the outcome: success,
     * or upload-error with the SFTP errors added to its messages.
     *
     * @param array<mixed> $x12_remote
     * @return array<mixed>
     */
    public static function uploadClaimFile(SFTP $sftp, array $x12_remote, string $claim_file_contents): array
    {
        $filename = is_string($x12_remote['x12_filename'] ?? null) ? $x12_remote['x12_filename'] : '';
        if (false === $sftp->put($filename, $claim_file_contents)) {
            $messages = is_array($x12_remote['messages'] ?? null) ? $x12_remote['messages'] : [];
            $messages[] = "Could not upload file.";
            $x12_remote['status'] = self::STATUS_UPLOAD_ERRROR;
            $x12_remote['messages'] = array_merge($messages, $sftp->getSFTPErrors());
            return $x12_remote;
        }

        $x12_remote['status'] = self::STATUS_SUCCESS;
        return $x12_remote;
    }

    /**
     * @param array<mixed> $credentials A tracker row joined to its x12_partners row
     */
    protected function validateSFTPCredentials(array $credentials): bool
    {
        $this->validationMessages = self::sftpSettingProblems($credentials);
        return $this->validationMessages === [];
    }

    /**
     * The port to connect to for a partner's SFTP Port setting: the setting
     * when it is a port number, DEFAULT_SFTP_PORT when it is empty, and null
     * when it is anything else.
     */
    public static function sftpPort(mixed $setting): ?int
    {
        if ($setting === null) {
            return self::DEFAULT_SFTP_PORT;
        }
        if (is_int($setting)) {
            $setting = (string) $setting;
        }
        if (!is_string($setting)) {
            return null;
        }
        $setting = trim($setting);
        if ($setting === '') {
            return self::DEFAULT_SFTP_PORT;
        }
        if (!ctype_digit($setting)) {
            return null;
        }
        // Leading zeros do not change the number: "000022" is port 22.
        $digits = ltrim($setting, '0');
        if ($digits === '' || strlen($digits) > 5) {
            return null;
        }
        $port = (int) $digits;
        return $port <= 65535 ? $port : null;
    }

    /**
     * What keeps a claim file from being sent with a partner's SFTP settings,
     * as messages for the tracker row; none when the settings are usable.
     *
     * @param array<mixed> $partner An x12_partners row (the x12_sftp_* columns)
     * @return list<string>
     */
    public static function sftpSettingProblems(array $partner): array
    {
        $problems = [];
        foreach (self::$x12_partner_field_keys as $key => $label) {
            if (empty($partner[$key])) {
                $problems[] = "`$label` is required";
            }
        }
        if (self::sftpPort($partner['x12_sftp_port'] ?? null) === null) {
            $problems[] = '`X12 SFTP Port` must be a port number (1 to 65535), or empty for port ' . self::DEFAULT_SFTP_PORT;
        }
        return $problems;
    }

    /**
     * @param array<mixed> $fields
     */
    public static function create(array $fields)
    {
        $now = self::formatTimestamp(time());
        $fields['created_at'] = $now;
        $fields['updated_at'] = $now;
        $remoteTracker = new X12RemoteTracker();
        return $remoteTracker->insert($fields);
    }

    /**
     * @param array<mixed> $fields
     */
    public function insert(array $fields)
    {
        $setQueryPart = $this->buildInsertColumns($this->onlyRealFields($fields));
        $sql = " INSERT INTO x12_remote_tracker SET ";
        $sql .= $setQueryPart['set'];

        return sqlInsert(
            $sql,
            $setQueryPart['bind']
        );
    }

    /**
     * @param array<mixed> $fields
     */
    public function update(array $fields)
    {
        if (is_array($fields['messages'])) {
            $fields['messages'] = json_encode($fields['messages']);
        }
        $fields['updated_at'] = self::formatTimestamp(time());
        $query = $this->buildUpdateColumns($this->onlyRealFields($fields));
        $sql = "UPDATE x12_remote_tracker SET ";
        $sql .= $query['set'];
        $sql .= "WHERE id = ?";
        $query['bind'][] = $fields['id'];
        return sqlStatement($sql, $query['bind']);
    }

    /**
     * Format a Unix timestamp for the created_at and updated_at columns, on a 24-hour clock.
     */
    private static function formatTimestamp(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }

    /**
     * @param array<mixed> $passed_in
     * @return array<mixed>
     */
    protected function onlyRealFields(array $passed_in): array
    {
        $realFields = [];
        foreach ($passed_in as $key => $value) {
            if (in_array($key, $this->getFields())) {
                $realFields[$key] = $value;
            }
        }
        return $realFields;
    }

    /**
     * Get the remote tracking entries by their status with the newest first
     *
     * @param string $status
     * @return array
     */
    public function fetchByStatus($status = self::STATUS_WAITING): ?array
    {
        return self::selectHelper(self::SELECT, [
            'join' => "JOIN x12_partners P ON P.id = R.x12_partner_id",
            'where' => "WHERE `status` = ?",
            'order' => 'ORDER BY R.created_at DESC',
            'data' => [$status]
        ]);
    }

    /**
     * @return array<mixed>|null
     */
    public function fetchAll(): ?array
    {
        return self::selectHelper(self::SELECT, [
            'join' => "JOIN x12_partners P ON P.id = R.x12_partner_id",
            'order' => 'ORDER BY R.updated_at DESC'
        ]);
    }
}
