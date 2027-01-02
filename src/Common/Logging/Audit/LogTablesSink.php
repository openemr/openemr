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
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OpenEMR\BC\ServiceContainer;
use Psr\Log\LoggerInterface;

class LogTablesSink implements SinkInterface
{
    private ?string $resolvedKey = null;

    private ?DbalException $unavailable = null;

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
        private readonly Connection $conn,
        private readonly string $chainKey = '',
        private readonly ?string $siteDir = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Writes one event in one transaction. A failed write is logged with
     * the event's metadata. Only a committed write raises the failure.
     */
    public function record(Event $event): void
    {
        try {
            if ($this->unavailable !== null) {
                throw $this->unavailable;
            }
            $this->store($event);
        } catch (DbalException $failure) {
            $this->rollBackQuietly();
            if ($this->eventWasRejected($failure)) {
                $this->logger()->error('An audit event was rejected', [
                    'event' => $event->committedContext(),
                    'exceptionClass' => $failure::class,
                ]);
                if ($event->committedWrite) {
                    throw new \RuntimeException('The audit log could not be written', 0, $failure);
                }

                return;
            }
            if ($failure instanceof ConnectionException && !$this->conn->isConnected()) {
                // Do not wait on a refused connection for every event of this request.
                $this->unavailable = $failure;
            }
            self::reportUnwritten($event, $failure, $this->logger());
            if ($event->committedWrite) {
                throw new \RuntimeException('The audit log could not be written', 0, $failure);
            }
        }
    }

    public static function reportUnwritten(Event $event, \Throwable $failure, LoggerInterface $logger): void
    {
        $logger->error(
            $event->committedWrite ? 'Committed audit events were not written' : 'Audit events were not written',
            [
                'events' => [$event->committedContext()],
                'exceptionClass' => $failure::class,
            ],
        );
    }

    private function store(Event $event): void
    {
        if ($this->resolvedKey === null || $this->resolvedKey === '') {
            // Look again after a missing key, so a restored file is used by a running process.
            $this->resolvedKey = $this->readChainKey();
        }
        $key = $this->resolvedKey;
        if ($key === '' && $this->siteDir !== null && AuditChainKey::hasArchive($this->siteDir)) {
            $key = AuditChainReader::currentKey(new AuditChainConnectionRows($this->conn), '', $this->siteDir);
            $this->resolvedKey = $key;
        }
        if ($key === '') {
            if ($this->storeUnlinked($event, '')) {
                $this->logger()->warning('The audit chain key is unavailable, so this event was stored without a chain link');
            }

            return;
        }
        // Wait one second for the anchor, not the server default.
        // Set it on every write so a replaced session cannot keep the default.
        $this->conn->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $logId = '';
        $committing = false;
        $invalidAnchor = false;
        try {
            $this->conn->beginTransaction();
            // Lock the anchor row before reading epoch or pending state so
            // MariaDB does not open its REPEATABLE READ snapshot while waiting.
            $anchor = $this->conn->fetchAssociative(
                'SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1 FOR UPDATE',
            );
            $epochRow = $this->conn->fetchAssociative(
                'SELECT mac, after_log_id FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1',
            );
            $anchorId = self::text(is_array($anchor) ? ($anchor['log_id'] ?? null) : null);
            $previous = self::text(is_array($anchor) ? ($anchor['chain'] ?? null) : null);
            $mac = self::text(is_array($anchor) ? ($anchor['mac'] ?? null) : null);
            $epoch = self::text(is_array($epochRow) ? ($epochRow['mac'] ?? null) : null);
            $epochAfter = self::text(is_array($epochRow) ? ($epochRow['after_log_id'] ?? null) : null);
            $epochAfter = $epochAfter === '' ? '0' : $epochAfter;
            if (!AuditChain::anchorIsValid($anchorId, $previous, $mac, AuditChain::anchorKey($key, $epoch)) && $this->chainKey === '' && $this->siteDir !== null) {
                // The key may have been changed since this process read it.
                $key = AuditChainReader::currentKey(new AuditChainConnectionRows($this->conn), $this->readChainKey(), $this->siteDir);
                $this->resolvedKey = $key;
            }
            if ($key === '' || !AuditChain::anchorIsValid($anchorId, $previous, $mac, AuditChain::anchorKey($key, $epoch))) {
                // Extending or replacing this anchor would hide the damage.
                $this->rollBackQuietly();
                $invalidAnchor = true;
            } else {
                [$logId, $chain] = $this->write($event, $previous, $key, '5');
                $chain = $this->linkDeferred($logId, $chain, $key, $epochAfter);
                $this->conn->executeStatement(
                    'UPDATE log_chain_anchor SET log_id = ?, chain = ?, mac = ? WHERE id = 1',
                    [$logId, $chain, AuditChain::anchorMac($logId, $chain, AuditChain::anchorKey($key, $epoch))],
                );
                $committing = true;
                $this->conn->commit();
            }
        } catch (DbalException $failure) {
            $this->rollBackQuietly();
            if ($committing) {
                $this->confirmCommit($event, $logId, $failure);

                return;
            }
            if (!$failure instanceof LockWaitTimeoutException && !$failure instanceof DeadlockException) {
                throw $failure;
            }
            $sealed = $this->storeUnlinked($event, $key);
            $this->logger()->warning($sealed
                ? 'The audit chain was busy, so this event waits for the next write to link it'
                : 'The audit chain key changed or is unavailable, so this event was stored without a chain link');
        }
        if ($invalidAnchor) {
            // Outside the anchor-lock catch, so a failed unlinked write is
            // reported as unwritten instead of sealed as a busy chain.
            $this->storeUnlinked($event, '');
            $this->logger()->error('The audit chain anchor is missing or invalid, so this event was stored without a chain link');
        }
    }

    /**
     * The key of the epoch that contains this log id, when a later rotation
     * has already closed that epoch. Null means the row is in the newest epoch.
     */
    private function keyForLogId(string $logId): ?string
    {
        $rows = $this->conn->fetchAllAssociative(
            'SELECT after_log_id, key_id, previous_key_id FROM log_chain_epoch ORDER BY epoch_no ASC'
        );
        if ($rows === []) {
            return null;
        }
        $index = 0;
        foreach ($rows as $position => $row) {
            $after = self::text($row['after_log_id'] ?? null);
            if ((int) $after >= (int) $logId) {
                break;
            }
            $index = $position + 1;
        }
        if ($index === count($rows)) {
            return null;
        }
        $keyId = $index === 0
            ? self::text($rows[0]['previous_key_id'] ?? null)
            : self::text($rows[$index - 1]['key_id'] ?? null);
        if ($keyId === '' || $this->siteDir === null) {
            return '';
        }

        return AuditChainKey::archived($this->siteDir, $keyId);
    }

    private function sealKey(string $key, string $logId): string
    {
        if ($this->chainKey !== '' || $this->siteDir === null) {
            return $key;
        }
        $epochKey = $this->keyForLogId($logId);
        if ($epochKey !== null) {
            return $epochKey;
        }
        $current = AuditChainReader::currentKey(new AuditChainConnectionRows($this->conn), $this->readChainKey(), $this->siteDir);
        $keyId = self::text($this->conn->fetchOne('SELECT key_id FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1'));
        if ($current !== '' && $keyId !== '' && $keyId !== AuditChainEpoch::keyId($current)) {
            $current = '';
        }
        $this->resolvedKey = $current === '' ? null : $current;

        return $current;
    }

    /**
     * Appends one chained row inside the caller's transaction and returns
     * its log id and link.
     *
     * @return array{string, string}
     */
    public function appendChained(Event $event, string $previous, string $key): array
    {
        return $this->write($event, $previous, $key, '5');
    }

    /**
     * Links rows that were stored while the anchor was locked. Only rows
     * with a valid seal are linked, so a row inserted without the key
     * stays outside the chain and shows on the report. The link is a new
     * row in log_chain_link. The sealed row itself is never changed, so
     * the writer needs no UPDATE privilege on the audit tables.
     */
    public function linkDeferred(string $afterId, string $previous, string $key, string $epochStartId = '0'): string
    {
        $rows = $this->conn->fetchAllAssociative(
            <<<'SQL'
            SELECT
                p.log_id,
                e.version,
                e.checksum,
                e.checksum_api,
                e.chain,
                k.log_id AS linked_log_id
            FROM log_chain_pending p
            LEFT JOIN log_comment_encrypt e ON e.log_id = p.log_id
            LEFT JOIN log_chain_link k ON k.log_id = p.log_id
            ORDER BY p.log_id ASC
            SQL,
        );
        $epochFloor = (int) $epochStartId;
        foreach ($rows as $row) {
            $logId = self::text($row['log_id'] ?? null);
            $linkedLogId = self::text($row['linked_log_id'] ?? null);
            $version = self::text($row['version'] ?? null);
            // Prune pending entries from prior epochs or already linked.
            if (($epochFloor > 0 && (int) $logId <= $epochFloor) || $linkedLogId !== '' || $version !== '7') {
                $this->conn->executeStatement(
                    'DELETE FROM log_chain_pending WHERE log_id = ?',
                    [$logId],
                );
                continue;
            }
            $checksum = self::text($row['checksum'] ?? null);
            $checksumApi = self::text($row['checksum_api'] ?? null);
            $seal = self::text($row['chain'] ?? null);
            if (!hash_equals(AuditChain::deferredSeal($logId, $checksum, $key, $checksumApi), $seal)) {
                continue;
            }
            $previous = AuditChain::link($previous, $logId, $checksum, $key, $checksumApi);
            $this->conn->executeStatement(
                'INSERT INTO log_chain_link (log_id, linked_after_log_id, chain) VALUES (?, ?, ?)',
                [$logId, $afterId, $previous],
            );
            $this->conn->executeStatement(
                'DELETE FROM log_chain_pending WHERE log_id = ?',
                [$logId],
            );
        }

        return $previous;
    }

    /**
     * With a key the row is sealed for later linking. Without one it has
     * only its checksum.
     */
    private function storeUnlinked(Event $event, string $key): bool
    {
        $logId = '';
        $seal = '';
        $committing = false;
        $locked = false;
        try {
            $this->lockDeferredWrites();
            $locked = true;
            $this->conn->beginTransaction();
            [$logId, $seal] = $this->write($event, '', $key, $key === '' ? '6' : '7');
            if ($seal !== '') {
                $this->conn->executeStatement(
                    'INSERT INTO log_chain_pending (log_id) VALUES (?)',
                    [$logId],
                );
            }
            $committing = true;
            $this->conn->commit();
        } catch (DbalException $failure) {
            $this->rollBackQuietly();
            if (!$committing) {
                throw $failure;
            }
            $this->confirmCommit($event, $logId, $failure);
        } catch (\RuntimeException $failure) {
            $this->rollBackQuietly();
            if ($failure->getMessage() !== 'Could not lock deferred audit writes before storing a sealed row') {
                throw $failure;
            }
            self::reportUnwritten($event, $failure, $this->logger());
            if ($event->committedWrite) {
                throw new \RuntimeException('The audit log could not be written', 0, $failure);
            }

            return false;
        } finally {
            if ($locked) {
                $this->unlockDeferredWrites();
            }
        }

        return $seal !== '';
    }

    /**
     * Serialize a deferred insert with epoch closure. An uncommitted deferred
     * row can have a lower id than a later committed row, so rotation must
     * wait until that insert commits before it records the closing digest.
     */
    private function lockDeferredWrites(): void
    {
        $got = $this->conn->fetchOne('SELECT GET_LOCK(?, 50)', [$this->deferredWriteLockName()]);
        if ($got !== 1 && $got !== '1') {
            throw new \RuntimeException('Could not lock deferred audit writes before storing a sealed row');
        }
    }

    private function unlockDeferredWrites(): void
    {
        try {
            $this->conn->fetchOne('SELECT RELEASE_LOCK(?)', [$this->deferredWriteLockName()]);
        } catch (DbalException) {
            // The connection is gone, and MariaDB releases its named locks with it.
        }
    }

    private function deferredWriteLockName(): string
    {
        $database = $this->conn->getDatabase();

        return 'oe-audit-deferred-' . md5(is_string($database) ? $database : '');
    }

    /**
     * The commit raised an error. Return when the row landed anyway.
     */
    private function confirmCommit(Event $event, string $logId, DbalException $failure): void
    {
        try {
            $stored = $this->conn->fetchAssociative('SELECT log_id FROM log_comment_encrypt WHERE log_id = ?', [$logId]);
        } catch (DbalException) {
            $this->logger()->error('An audit event may not have been written after an unclear commit', [
                'outcome' => 'unknown',
                'events' => [$event->committedContext()],
                'exceptionClass' => $failure::class,
            ]);
            if ($event->committedWrite) {
                // The caller keeps the full event. Nothing writes it again.
                throw new \RuntimeException('The audit log may not have been written', 0, $failure);
            }

            return;
        }
        if (!is_array($stored)) {
            throw $failure;
        }
    }

    private function rollBackQuietly(): void
    {
        try {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } catch (DbalException) {
            // The original failure is the one that is reported.
        }
    }

    private function readChainKey(): string
    {
        if ($this->chainKey !== '') {
            return $this->chainKey;
        }
        if ($this->siteDir === null || $this->siteDir === '') {
            return '';
        }
        try {
            return AuditChainKey::fromSiteDirectory($this->siteDir, false)->value();
        } catch (\RuntimeException) {
            return '';
        }
    }

    /**
     * @return array{string, string}
     */
    private function write(Event $event, string $previous, string $key, string $version): array
    {
        $api = $event->api;
        $apiLogData = [];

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
        if ($version === '7') {
            // Checked after the id is taken, so a key change that committed
            // before this row cannot leave it sealed with the earlier key.
            $key = $this->sealKey($key, $lastLogId);
            $version = $key === '' ? '6' : '7';
        }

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

        $chain = match ($version) {
            '5' => AuditChain::link($previous, $lastLogId, $checksum, $key, $checksumGenerateApi),
            '7' => AuditChain::deferredSeal($lastLogId, $checksum, $key, $checksumGenerateApi),
            default => null,
        };

        // 2. insert associated entry (in addition to calculating and storing applicable checksums) into log_comment_encrypt
        $this->conn->insert('log_comment_encrypt', [
            'log_id' => $lastLogId,
            'encrypt' => 'No', // DB is a Yes/No enum instead of bool :( (see #12118)
            'checksum' => $checksum,
            'checksum_api' => $checksumGenerateApi,
            'version' => $version,
            'chain' => $chain,
        ]);

        // 3. if api log entry, then insert insert associated entry into api_log
        if ($api !== null) {
            $this->conn->insert('api_log', $apiLogData);
        }

        return [$lastLogId, $chain ?? ''];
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

    private function logger(): LoggerInterface
    {
        return $this->logger ?? ServiceContainer::getLogger();
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '';
    }
}
