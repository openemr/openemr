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
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OpenEMR\BC\ServiceContainer;
use Psr\Log\LoggerInterface;

readonly class LogTablesSink implements BatchSink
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
    public function __construct(
        private Connection $conn,
        private string $chainKey = '',
        private AuditEventBuffer $buffer = new AuditEventBuffer(),
        private ?string $siteDir = null,
        private ?LoggerInterface $logger = null,
    ) {
    }


    public function record(Event $event): void
    {
        $this->buffer->add($event);
    }

    /**
     * Logs committed events that are still buffered after a failed flush.
     */
    public function reportUnwrittenCommitted(\Throwable $failure): void
    {
        $this->logUnwrittenCommitted($failure);
    }

    /**
     * Writes every event buffered for this request in one transaction.
     */
    public function flush(): void
    {
        $events = $this->buffer->pending();
        if ($events === []) {
            return;
        }
        $chainKey = $this->resolvedChainKey();
        if ($chainKey === '') {
            if ($this->writeWithoutChain($events, 'missing-key')) {
                return;
            }
            throw new \RuntimeException('The audit log could not be written without a chain key');
        }
        $previous = '';
        $anchorUpdated = false;
        $attemptIds = [];
        $commitStarted = false;

        try {
            $this->conn->beginTransaction();
            $previous = $this->anchorChain() ?? '';
            if ($previous === '') {
                if ($this->ledgerAlreadyChained()) {
                    $this->rollBackQuietly();
                    if ($this->writeWithoutChain($events, 'missing-anchor')) {
                        return;
                    }
                    throw new \RuntimeException('The audit chain anchor is missing');
                }
                $this->conn->executeStatement(
                    'INSERT INTO log_chain_anchor (id, log_id, chain) VALUES (1, 0, ?)'
                    . ' ON DUPLICATE KEY UPDATE id = id',
                    [AuditChain::genesis()],
                );
                $previous = $this->anchorChain() ?? AuditChain::genesis();
            }
            $wroteChain = false;
            foreach ($events as $event) {
                $this->conn->executeStatement('SAVEPOINT audit_event');
                try {
                    $next = $this->write($event, $previous, $chainKey, $attemptIds);
                    $this->conn->executeStatement('RELEASE SAVEPOINT audit_event');
                    if ($next !== $previous) {
                        $previous = $next;
                        $wroteChain = true;
                    }
                } catch (DbalException $failure) {
                    $this->rollbackEventSavepoint($failure);
                    if (!$this->eventWasRejected($failure)) {
                        throw $failure;
                    }
                    $this->logRejectedEvent($event, $failure);
                }
            }
            if ($wroteChain && $this->buffer->lastLogId !== '0') {
                $this->conn->executeStatement(
                    'UPDATE log_chain_anchor SET log_id = ?, chain = ? WHERE id = 1',
                    [$this->buffer->lastLogId, $previous],
                );
                $anchorUpdated = true;
            }
            $commitStarted = true;
            $this->conn->commit();
            $this->buffer->drain();
        } catch (\Throwable $failure) {
            if ($failure instanceof LockWaitTimeoutException || $failure instanceof DeadlockException) {
                $this->rollBackQuietly();
                if ($this->writeWithoutChain($events)) {
                    return;
                }
            }
            $this->rollBackQuietly();
            if ($commitStarted) {
                $landed = $this->attemptStored($attemptIds);
                if ($landed === true || $landed === null) {
                    if ($landed === null) {
                        $this->logUnclearCommit($failure);
                    }
                    $this->buffer->drain();

                    return;
                }
            }
            $committed = $anchorUpdated ? $this->committedBatch($previous) : false;
            if ($committed !== false) {
                if ($committed === null) {
                    $this->logUnclearCommit($failure);
                }
                $this->buffer->drain();

                return;
            }
            $this->rollBackQuietly();
            if (!$failure instanceof DbalException) {
                throw $failure;
            }
            throw new \RuntimeException('The audit log could not be written', 0, $failure);
        }
    }

    public function __destruct()
    {
        try {
            $this->flush();
        } catch (\RuntimeException $failure) {
            $this->logUnwrittenCommitted($failure);
        } finally {
            $this->releaseAuditConnection();
        }
    }

    /**
     * The last attempt failed. Log committed changes that are still buffered.
     * A later successful flush drains the buffer and does not reach this.
     */

    /**
     * @return array{current_datetime: string, event: string, category: string|null, success: int}
     */
    private static function ordinaryContext(Event $event): array
    {
        return [
            'current_datetime' => $event->current_datetime,
            'event' => $event->event,
            'category' => $event->category,
            'success' => $event->success,
        ];
    }

    private function logUnwrittenCommitted(\Throwable $failure): void
    {
        $pending = [];
        $ordinary = [];
        foreach ($this->buffer->pending() as $event) {
            if ($event->committedWrite) {
                $pending[] = $event->committedContext();
                continue;
            }
            $ordinary[] = self::ordinaryContext($event);
        }
        if ($pending === [] && $ordinary === []) {
            return;
        }
        $logger = $this->logger ?? ServiceContainer::getLogger();
        if ($pending !== []) {
            $logger->error('Committed audit events were not written', [
                'events' => $pending,
                'exceptionClass' => $failure::class,
            ]);
        }
        if ($ordinary !== []) {
            $logger->error('Audit events were not written', [
                'events' => $ordinary,
                'exceptionClass' => $failure::class,
            ]);
        }
        $this->buffer->drain();
    }


    /**
     * Drop the audit session so the request does not keep a second
     * database connection after the batch is finished.
     */
    private function releaseAuditConnection(): void
    {
        $this->conn->close();
    }

    private function rollBackQuietly(): void
    {
        try {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } catch (DbalException) {
            // The original failure is the one the caller sees.
        }
    }

    /**
     * The anchor lock was busy. Store the rows without a chain link.
     *
     * @param list<Event> $events
     */
    private function writeWithoutChain(array $events, string $reason = 'busy'): bool
    {
        $attemptIds = [];
        $commitStarted = false;
        try {
            $this->conn->beginTransaction();
            foreach ($events as $event) {
                $this->conn->executeStatement('SAVEPOINT audit_event');
                try {
                    $this->write($event, '', '', $attemptIds);
                    $this->conn->executeStatement('RELEASE SAVEPOINT audit_event');
                } catch (DbalException $failure) {
                    $this->rollbackEventSavepoint($failure);
                    if (!$this->eventWasRejected($failure)) {
                        throw $failure;
                    }
                    $this->logRejectedEvent($event, $failure);
                }
            }
            $commitStarted = true;
            $this->conn->commit();
            $this->buffer->drain();
            if ($reason === 'missing-anchor') {
                $this->logMissingAnchor(count($events));
            } elseif ($reason === 'missing-key') {
                $this->logMissingKey(count($events));
            } else {
                $this->logBusyChain(count($events));
            }

            return true;
        } catch (DbalException $failure) {
            $this->rollBackQuietly();
            if ($commitStarted) {
                $landed = $this->attemptStored($attemptIds);
                if ($landed === true || $landed === null) {
                    if ($landed === null) {
                        $this->logUnclearCommit($failure);
                    }
                    $this->buffer->drain();

                    return true;
                }
            }

            return false;
        }
    }

    /**
     * A deadlock already removed the savepoints. Rolling back to one
     * raises a second error and hides the deadlock, so the fallback
     * never runs.
     */
    private function rollbackEventSavepoint(DbalException $failure): void
    {
        if ($failure instanceof DeadlockException || $failure instanceof LockWaitTimeoutException) {
            throw $failure;
        }
        if (!$this->conn->isTransactionActive()) {
            return;
        }
        try {
            $this->conn->executeStatement('ROLLBACK TO SAVEPOINT audit_event');
        } catch (DbalException) {
            throw $failure;
        }
    }

    /**
     * The access record was stored. The chain link was not, because the
     * anchor row was locked.
     */
    private function logBusyChain(int $count): void
    {
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $logger->warning('The audit chain was busy, so this batch was stored without a chain link', [
            'events' => $count,
        ]);
    }

    private function logMissingKey(int $count): void
    {
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $logger->warning('The audit chain key is unavailable, so this batch was stored without a chain link', [
            'events' => $count,
        ]);
    }

    /**
     * The chain already has links and the anchor row is gone. The new
     * rows are stored without a link. A replacement anchor is not written.
     */
    private function logMissingAnchor(int $count): void
    {
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $logger->error('The audit chain anchor is missing, so this batch was stored without a chain link', [
            'events' => $count,
        ]);
    }

    /**
     * The chain key for this flush. An empty constructor key is read from the site.
     */
    private function resolvedChainKey(): string
    {
        if ($this->chainKey !== '') {
            return $this->chainKey;
        }
        if ($this->siteDir === null || $this->siteDir === '') {
            return '';
        }

        $path = $this->siteDir . '/documents/logs_and_misc/audit-chain.key';
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }

        try {
            return AuditChainKey::fromSiteDirectory($this->siteDir, false)->value();
        } catch (\RuntimeException) {
            return '';
        }
    }

    /**
     * The anchor link, or null when the row is missing or blank.
     */
    private function anchorChain(): ?string
    {
        // One anchor row for the whole site. Wait one second, not the
        // server lock timeout, so a busy chain cannot hold this connection
        // until innodb_lock_wait_timeout.
        $this->conn->executeStatement('SET @openemr_audit_lock_wait = @@SESSION.innodb_lock_wait_timeout');
        $this->conn->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $anchor = $this->conn->fetchAssociative(
                'SELECT chain FROM log_chain_anchor WHERE id = 1 FOR UPDATE',
            );
        } finally {
            $this->conn->executeStatement('SET SESSION innodb_lock_wait_timeout = @openemr_audit_lock_wait');
        }
        if (!is_array($anchor)) {
            return null;
        }
        $stored = $anchor['chain'] ?? null;
        if (!is_string($stored) || $stored === '') {
            return null;
        }

        return $stored;
    }

    /**
     * True when one id from this unchained attempt is already stored.
     * Null when the lookup itself fails. An empty attempt is false.
     *
     * @param list<string> $attemptIds
     */
    private function attemptStored(array $attemptIds): ?bool
    {
        if ($attemptIds === []) {
            return false;
        }
        try {
            if ($this->conn->isTransactionActive()) {
                return false;
            }
            $row = $this->conn->fetchAssociative(
                'SELECT log_id FROM log_comment_encrypt WHERE log_id IN ('
                . implode(', ', array_fill(0, count($attemptIds), '?'))
                . ') LIMIT 1',
                $attemptIds,
            );
        } catch (DbalException) {
            return null;
        }

        return is_array($row);
    }

    /**
     * True when this batch's last row holds the link just written.
     * A later writer may already have moved the anchor. False when that
     * row is absent. Null when the connection cannot say, which must not
     * be written again.
     */
    private function committedBatch(string $expectedChain): ?bool
    {
        try {
            if ($this->conn->isTransactionActive()) {
                return false;
            }
            $logId = $this->buffer->lastLogId;
            if ($logId === '' || $logId === '0') {
                return false;
            }
            $anchor = $this->conn->fetchAssociative(
                'SELECT chain FROM log_comment_encrypt WHERE log_id = ?',
                [$logId],
            );
        } catch (DbalException) {
            return null;
        }
        if (!is_array($anchor)) {
            return false;
        }
        $stored = $anchor['chain'] ?? null;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return hash_equals($expectedChain, $stored);
    }

    /**
     * The commit result could not be read. The batch is dropped so a later
     * flush does not append a second copy.
     */
    private function logUnclearCommit(\Throwable $failure): void
    {
        $pending = [];
        $ordinary = [];
        foreach ($this->buffer->pending() as $event) {
            if ($event->committedWrite) {
                $pending[] = $event->committedContext();
                continue;
            }
            $ordinary[] = self::ordinaryContext($event);
        }
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $context = [
            'outcome' => 'unknown',
            'events' => $pending,
            'exceptionClass' => $failure::class,
        ];
        if ($ordinary !== []) {
            $context['other_events'] = $ordinary;
        }
        $logger->error('An audit batch was not written again after an unclear commit', $context);
    }

    /**
     * A chain that already has links cannot be extended with a new key.
     */
    private function ledgerAlreadyChained(): bool
    {
        try {
            $row = $this->conn->fetchAssociative(
                "SELECT 1 AS found FROM log_comment_encrypt"
                . " WHERE (chain IS NOT NULL AND chain <> '') OR version = 5 LIMIT 1",
            );
        } catch (DbalException $failure) {
            throw new \RuntimeException('The audit chain could not be read', 0, $failure);
        }

        return is_array($row);
    }

    /**
     * @param list<string> $attemptIds
     */
    private function write(Event $event, string $previous, string $chainKey, array &$attemptIds): string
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
        $this->conn->insert('log', $logData);
        $lastLogId = (string) $this->conn->lastInsertId();

        $checksum = AuditChain::boundedChecksum(array_values($logData));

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
            $checksumGenerateApi = AuditChain::boundedChecksum(array_values($apiLogData));
        }

        if ($chainKey === '') {
            $this->conn->insert('log_comment_encrypt', [
                'log_id' => $lastLogId,
                'encrypt' => 'No',
                'checksum' => $checksum,
                'checksum_api' => $checksumGenerateApi,
                'version' => '6',
                'chain' => null,
            ]);
            $attemptIds[] = $lastLogId;
            if ($api !== null) {
                $apiLogData['log_id'] = $lastLogId;
                $this->conn->insert('api_log', $apiLogData);
            }

            return $previous;
        }

        $chain = AuditChain::link($previous, $lastLogId, $checksum, $chainKey, $checksumGenerateApi);

        // 2. insert associated entry (in addition to calculating and storing applicable checksums) into log_comment_encrypt
        $logCommentData = [
            'log_id' => $lastLogId,
            'encrypt' => 'No', // DB is a Yes/No enum instead of bool :( (see #12118)
            'checksum' => $checksum,
            'checksum_api' => $checksumGenerateApi,
            'version' => '5',
            'chain' => $chain,
        ];
        $this->conn->insert('log_comment_encrypt', $logCommentData);

        // 3. if api log entry, then insert insert associated entry into api_log
        if ($api !== null) {
            $apiLogData['log_id'] = $lastLogId;
            $this->conn->insert('api_log', $apiLogData);
        }

        $this->buffer->lastLogId = $lastLogId;

        return $chain;
    }

    /**
     * A payload the database refused. A connection failure is not one of these.
     */
    private function eventWasRejected(DbalException $failure): bool
    {
        if (!$failure instanceof DriverException) {
            return false;
        }
        $state = $failure->getSQLState();

        return is_string($state) && (str_starts_with($state, '22') || str_starts_with($state, '23'));
    }

    /**
     * The rejected event is reported and is not written again on the next flush.
     */
    private function logRejectedEvent(Event $event, DbalException $failure): void
    {
        $logger = $this->logger ?? ServiceContainer::getLogger();
        $context = [
            'event' => $event->event,
            'category' => $event->category,
            'exceptionClass' => $failure::class,
        ];
        if ($event->committedWrite) {
            $context['event'] = $event->committedContext();
        }
        $logger->error('An audit event was rejected', $context);
    }
}
