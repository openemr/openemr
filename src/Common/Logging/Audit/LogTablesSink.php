<?php

/**
 * Audit event sink that writes to log tables:
 * - log
 * - log_comment_encrypt
 * - api_log
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Doctrine\DBAL\Connection;
use OpenEMR\BC\ServiceContainer;

class LogTablesSink implements SinkInterface
{
    /**
     * CRITICAL: The connection must be separate from the one used for other
     * database operations. If it's not, autoincrement IDs will start
     * cross-talking during SQL events being logged, since it's stateful across
     * the connection rather than the query.
     *
     * If $crypto is set, the api body data will be stored encrypted and
     * marked as such. If null, they will be blanked out.
     */
    private ?Connection $application = null;

    /**
     * @param null|\Closure(): Connection $fallback opened with the application
     *        account only when the dedicated account cannot connect
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly ?\Closure $fallback = null,
    ) {
    }

    public function record(Event $event): void
    {
        $api = $event->api;

        // 1. insert entry into log table
        $logData = [
            'date' => $event->current_datetime,
            'event' => $event->event,
            'category' => $event->category,
            'user' => $event->user,
            'groupname' => $event->group,
            'comments' => $event->comments,
            'user_notes' => $event->user_notes,
            'patient_id' => $event->patientId,
            'success' => $event->success,
            // crt_user stored SSL client certificate CN for ATNA compliance (2010).
            // Client cert auth was never integrated with login; column is vestigial.
            'crt_user' => '',
            'log_from' => $event->logFrom,
            'menu_item_id' => $event->menuItemId,
            'ccda_doc_id' => $event->ccdaDocId,
        ];
        $conn = $this->insertLog($logData);
        $lastLogId = $conn->lastInsertId();

        $checksum = hash('sha3-512', implode('', array_values($logData)));

        if ($api === null) {
            $checksumGenerateApi = '';
        } else {
            //...
            // api log
            $ipAddress = collectIpAddresses()['ip_string'];
            $apiLogData = [
                'log_id' => $lastLogId,
                'user_id' => $api['user_id'],
                // Empty-string default keeps checksums of rows logged before the
                // client_id column existed verifiable by the tamper report.
                'client_id' => $api['client_id'] ?? '',
                'patient_id' => $api['patient_id'],
                'ip_address' => $ipAddress,
                'method' => $api['method'],
                'request' => $api['request'],
                'request_url' => $api['request_url'],
                'request_body' => $api['request_body'],
                'response' => $api['response'],
                'created_time' => $event->current_datetime,
            ];
            $checksumGenerateApi = hash('sha3-512', implode('', array_values($apiLogData)));
        }

        // 2. insert associated entry (in addition to calculating and storing applicable checksums) into log_comment_encrypt
        $logCommentData = [
            'log_id' => $lastLogId,
            'encrypt' => 'No', // DB is a Yes/No enum instead of bool :( (see #12118)
            'checksum' => $checksum,
            'checksum_api' => $checksumGenerateApi,
            'version' => '4',
        ];
        $conn = $this->insertCompanion($conn, 'log_comment_encrypt', $logCommentData);

        // 3. if api log entry, then insert insert associated entry into api_log
        if ($api !== null) {
            $this->insertCompanion($conn, 'api_log', $apiLogData);
        }
    }

    /**
     * The first insert is the reconnect. A connection failure has not written
     * a row, so the same event is written once on the application account.
     *
     * @param array<string, mixed> $logData
     */
    private function insertLog(array $logData): Connection
    {
        if ($this->application instanceof Connection) {
            $this->application->insert('log', $logData);

            return $this->application;
        }
        try {
            $this->conn->insert('log', $logData);

            return $this->conn;
        } catch (\Doctrine\DBAL\Exception $failure) {
            if ($this->fallback === null || !self::isConnectFailure($failure)) {
                throw $failure;
            }
            self::logRefusal($failure);
        }

        $fallback = $this->openFallback();
        $fallback->insert('log', $logData);

        return $fallback;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function insertCompanion(Connection $conn, string $table, array $data): Connection
    {
        try {
            $conn->insert($table, $data);

            return $conn;
        } catch (\Doctrine\DBAL\Exception $failure) {
            if ($conn !== $this->conn || $this->fallback === null || !self::isConnectFailure($failure)) {
                throw $failure;
            }
            self::logRefusal($failure);
        }

        $fallback = $this->application instanceof Connection ? $this->application : $this->openFallback();
        $fallback->insert($table, $data);

        return $fallback;
    }

    private function openFallback(): Connection
    {
        if ($this->fallback === null) {
            throw new \RuntimeException('The audit database account could not be used.');
        }
        $opened = ($this->fallback)();
        $this->application = $opened;

        return $opened;
    }

    private static function logRefusal(\Doctrine\DBAL\Exception $failure): void
    {
        ServiceContainer::getLogger()->error('The audit database account could not be used', [
            'exception' => $failure::class,
            'code' => $failure->getCode(),
        ]);
    }

    /**
     * True only for errors known to fail before statement execution.
     * ConnectionLost (2006/4031) and 2013 (lost response during query) are
     * excluded because an INSERT may already have committed.
     */
    public static function isConnectFailure(\Doctrine\DBAL\Exception $failure): bool
    {
        // 1142 is a missing table privilege. The server rejects the statement
        // before it writes a row, so the application account can still log it.
        // 3118 (MySQL) and 4151 (MariaDB 11.8+) are ER_ACCOUNT_HAS_BEEN_LOCKED.
        // 1130 (host not allowed), 1203/1226 (max user connections), 1698 (auth
        // plugin), 1820/1862 (expired password), and 2026/3159 (TLS refusal) all
        // reject the connection or statement before any row is written.
        $codes = [
            '1044',
            '1045',
            '1049',
            '1130',
            '1142',
            '1203',
            '1226',
            '1698',
            '1820',
            '1862',
            '2002',
            '2003',
            '2026',
            '3118',
            '3159',
            '4151',
        ];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \Doctrine\DBAL\Exception\ConnectionLost) {
                return false;
            }
            if ($current instanceof \Doctrine\DBAL\Exception\ConnectionException) {
                return true;
            }
            if (in_array((string) $current->getCode(), $codes, true)) {
                return true;
            }
        }

        return false;
    }
}
