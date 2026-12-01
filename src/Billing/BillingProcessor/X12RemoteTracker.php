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

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\BaseService;
use phpseclib3\Net\SFTP;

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
        'x12_sftp_local_dir' => 'X12 SFTP Local Dir',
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
        foreach ($x12_remotes as $x12_remote) {
            if (!is_array($x12_remote)) {
                continue;
            }
            // A file queued to be sent again still has its earlier messages, stored as JSON.
            $x12_remote['messages'] = X12RemoteTrackerActions::decodeMessages($x12_remote['messages'] ?? null);

            // Make sure required parameters are filled in on the X12 partner form, otherwise, log a message
            if (false === $remoteTracker->validateSFTPCredentials($x12_remote)) {
                // there was a problem, get messages, log them and continue
                $x12_remote['status'] = self::STATUS_PARAMETER_ERROR;
                $x12_remote['messages'] = array_merge($x12_remote['messages'], $remoteTracker->validationMessages);
                $remoteTracker->update($x12_remote);
                continue;
            }

            // Make sure local claim file exists and can we have permission to read it
            // We try both the SFTP directory and the edi root directory
            $claim_file = $x12_remote['x12_sftp_local_dir'] . $x12_remote['x12_filename'];
            if (!file_exists($claim_file)) {
                $claim_file = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/edi/" . $x12_remote['x12_filename'];
            }

            $claim_file_contents = file_get_contents($claim_file);
            if (false === $claim_file_contents) {
                $x12_remote['status'] = self::STATUS_CLAIM_FILE_ERROR;
                $x12_remote['messages'][] = "Could not open local claim file: `$claim_file`";
                $remoteTracker->update($x12_remote);
                continue;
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
                $remoteTracker->update($x12_remote);
                continue;
            }

            if (false === $sftp->chdir($x12_remote['x12_sftp_remote_dir'])) {
                $x12_remote['status'] = self::STATUS_CHDIR_ERROR;
                $x12_remote['messages'][] = "Could not change to SFTP remote DIR.";
                $x12_remote['messages'] = array_merge($x12_remote['messages'], $sftp->getSFTPErrors());
                $remoteTracker->update($x12_remote);
                continue;
            }

            // Change status from waiting to in-progress, upload the file and record the outcome
            try {
                $remoteTracker->sendUnderLock(
                    $sendLock,
                    $x12_remote,
                    static fn(array $taken): array => self::uploadClaimFile($sftp, $taken, $claim_file_contents)
                );
            } finally {
                // Disconnect from the remote server
                $sftp->disconnect();
            }
        }
    }

    /**
     * Send one waiting file while holding its send lock: mark it in progress,
     * run the upload, and record the outcome the upload returns. The lock is
     * held from before the file is marked until after the outcome is stored,
     * so the file cannot be marked as resolved in between (see
     * X12RemoteTrackerActions::resolve()), and two runs cannot send it twice.
     *
     * @param array<mixed> $x12_remote The tracker row as this run read it
     * @param \Closure(array<mixed>): array<mixed> $upload Uploads the file and returns the row with the outcome
     * @return bool false when the file was left alone: another run holds it, or it is no longer waiting
     */
    public function sendUnderLock(X12RemoteSendLock $sendLock, array $x12_remote, \Closure $upload): bool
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
            // The row was read before the lock was taken: another run may have sent it since.
            $status = QueryUtils::fetchSingleValue('SELECT `status` FROM `x12_remote_tracker` WHERE `id` = ?', 'status', [$id]);
            if ($status !== self::STATUS_WAITING) {
                return false;
            }
            $x12_remote['status'] = self::STATUS_IN_PROGRESS;
            $this->update($x12_remote);
            $this->update($upload($x12_remote));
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

        $results = sqlInsert(
            $sql,
            $setQueryPart['bind']
        );

        return $results;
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
        array_push($query['bind'], $fields['id']);
        $results = sqlStatement($sql, $query['bind']);
        return $results;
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
    public function fetchByStatus($status = self::STATUS_WAITING)
    {
        $waiting = self::selectHelper(self::SELECT, [
            'join' => "JOIN x12_partners P ON P.id = R.x12_partner_id",
            'where' => "WHERE `status` = ?",
            'order' => 'ORDER BY R.created_at DESC',
            'data' => [$status]
        ]);

        return $waiting;
    }

    public function fetchAll()
    {
        $all = self::selectHelper(self::SELECT, [
            'join' => "JOIN x12_partners P ON P.id = R.x12_partner_id",
            'order' => 'ORDER BY R.updated_at DESC'
        ]);

        return $all;
    }
}
