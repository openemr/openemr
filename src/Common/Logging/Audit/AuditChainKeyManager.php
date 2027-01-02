<?php

/**
 * Restarts the audit chain or rotates its key without changing stored rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class AuditChainKeyManager
{
    private const string LAST_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.linked_after_log_id, c.log_id) AS link_pos,
            COALESCE(k.chain, c.chain) AS chain
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        WHERE
            c.log_id >= ?
            AND (
                (c.chain IS NOT NULL AND c.chain <> '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) DESC,
            COALESCE(k.id, 0) DESC,
            c.log_id DESC
        LIMIT 1
        SQL;

    public function __construct(
        private Connection $conn,
        private string $siteDir,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private string $sapi = PHP_SAPI,
    ) {
    }

    public function apply(AuditChainKeyChange $change): AuditChainEpoch
    {
        if ($this->sapi !== 'cli') {
            throw new AuditChainRefusal('The audit chain key can only be changed from the command line.');
        }
        try {
            $stored = AuditChainKey::current($this->siteDir);
        } catch (\RuntimeException $failure) {
            throw new AuditChainRefusal(
                'The key directory is not writable, or audit-chain.key exists but cannot be read. Run this as the web server user.',
                0,
                $failure,
            );
        }

        $newKey = AuditChainKey::generate();
        $rows = new AuditChainConnectionRows($this->conn);
        $lockName = 'oe-audit-deferred-' . md5(is_string($this->conn->getDatabase()) ? $this->conn->getDatabase() : '');
        $gotLock = $this->conn->fetchOne('SELECT GET_LOCK(?, 50)', [$lockName]);
        if ($gotLock !== 1 && $gotLock !== '1') {
            throw new AuditChainRefusal('Could not lock deferred audit writes before closing the epoch.');
        }
        try {
            $this->conn->beginTransaction();
            try {
                $anchor = $this->conn->fetchAssociative('SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1 FOR UPDATE');
                $key = AuditChainReader::currentKey($rows, $stored, $this->siteDir);
                $history = AuditChainHistory::load($rows, $key, fn (string $id): string => AuditChainKey::archived($this->siteDir, $id));
                $opened = $history->latest();
                $index = count($history->epochs);
                $from = $history->start($index);
                $last = $this->conn->fetchAssociative(self::LAST_SQL, [$from]);

                $anchorId = self::text($anchor === false ? null : $anchor['log_id']);
                $anchorChain = self::text($anchor === false ? null : $anchor['chain']);
                $anchorMac = self::text($anchor === false ? null : $anchor['mac']);
                $state = $this->assess($rows, $history, $key, $anchor === false, $anchorId, $anchorChain, $anchorMac, $last);

                if ($change->kind === AuditChainEpochKind::Rotation && $state !== AuditChainState::Verified) {
                    throw new AuditChainRefusal('Rotation needs a chain that verifies. Found: ' . $state->value . '. Investigate, then use restart if the chain cannot be recovered.');
                }
                if ($change->kind === AuditChainEpochKind::Restart && $state === AuditChainState::Verified) {
                    throw new AuditChainRefusal('The chain verifies, so there is nothing to restart. Use rotate to change the key.');
                }

                $sink = new LogTablesSink(conn: $this->conn, chainKey: $newKey, logger: $this->logger);
                $previousId = self::text($last === false ? '0' : ($last['link_pos'] ?? $last['log_id']));
                $previousChain = self::text($last === false ? null : $last['chain']);
                if ($state === AuditChainState::Verified) {
                    $linked = $sink->linkDeferred($anchorId, $anchorChain, $key, $opened->afterLogId ?? '0');
                    if ($linked !== $anchorChain) {
                        $last = $this->conn->fetchAssociative(self::LAST_SQL, [$from]);
                        $previousId = self::text($last === false ? '0' : ($last['link_pos'] ?? $last['log_id']));
                        $previousChain = $linked;
                    }
                }

                $previousKeyId = $opened->keyId ?? '';
                if ($opened === null && $key !== '' && ($state !== AuditChainState::AnchorInvalid && $state !== AuditChainState::AnchorMissing || ($last !== false && AuditChainReader::signedLink($rows, $previousId, $key)))) {
                    $previousKeyId = AuditChainEpoch::keyId($key);
                }
                if ($stored !== '') {
                    AuditChainKey::archive($this->siteDir, $stored);
                }
                AuditChainKey::archive($this->siteDir, $newKey);

                $now = $this->clock->now()->format('Y-m-d H:i:s');
                $event = new Event(
                    current_datetime: $now,
                    event: $change->kind->event(),
                    category: 'Security Administration',
                    user: $change->actor,
                    group: 'Default',
                    comments: base64_encode(sprintf(
                        'Audit chain %s by %s (%s). Condition found: %s. Reason: %s',
                        $change->kind->value,
                        $change->actor,
                        $change->osAccount,
                        $state->value,
                        $change->reason,
                    )),
                    user_notes: '',
                    patientId: null,
                    success: 1,
                    logFrom: 'open-emr',
                    menuItemId: null,
                    ccdaDocId: null,
                    api: null,
                );
                $boundary = (string) max(
                    (int) self::text($this->conn->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log')),
                    (int) self::text($this->conn->fetchOne('SELECT COALESCE(MAX(log_id), 0) FROM log_comment_encrypt')),
                );
                if ((int) $boundary <= (int) ($opened->afterLogId ?? '0')) {
                    throw new AuditChainRefusal('There is no audit row to close an epoch after.');
                }
                [$digest, $count] = AuditChainHistory::digest($rows, $opened, $boundary);
                $highestEpoch = (int) self::text($this->conn->fetchOne('SELECT COALESCE(MAX(epoch_no), 0) FROM log_chain_epoch'));
                $epoch = (new AuditChainEpoch(
                    number: (string) (max($index, $highestEpoch) + 1),
                    kind: $change->kind,
                    afterLogId: $boundary,
                    createdAt: $now,
                    actor: $change->actor,
                    osAccount: $change->osAccount,
                    reason: $change->reason,
                    keyId: AuditChainEpoch::keyId($newKey),
                    previousKeyId: $previousKeyId,
                    previousState: $state,
                    previousLogId: $previousId,
                    previousChain: $previousChain,
                    previousAnchor: $anchor === false ? '' : $anchorId . '|' . $anchorChain . '|' . $anchorMac,
                    previousRows: $count,
                    previousDigest: $digest,
                ))->signed($newKey, $key);

                $this->conn->insert('log_chain_epoch', $epoch->columns());
                [$markerId, $chain] = $sink->appendChained($event, $epoch->mac, $newKey);
                $mac = AuditChain::anchorMac($markerId, $chain, AuditChain::anchorKey($newKey, $epoch->mac));
                if ($anchor === false) {
                    $this->conn->executeStatement('INSERT INTO log_chain_anchor (id, log_id, chain, mac) VALUES (1, ?, ?, ?)', [$markerId, $chain, $mac]);
                } else {
                    $this->conn->executeStatement('UPDATE log_chain_anchor SET log_id = ?, chain = ?, mac = ? WHERE id = 1', [$markerId, $chain, $mac]);
                }
                $this->conn->commit();
            } catch (DbalException | \RuntimeException $failure) {
                if ($this->conn->isTransactionActive()) {
                    $this->conn->rollBack();
                }
                throw $failure;
            }
        } finally {
            try {
                $this->conn->fetchOne('SELECT RELEASE_LOCK(?)', [$lockName]);
            } catch (DbalException) {
                // The connection is gone, and MariaDB releases its named locks with it.
            }
        }

        $this->logger->warning('The audit chain key was changed', [
            'kind' => $epoch->kind->value,
            'epoch' => $epoch->number,
            'logId' => $markerId,
            'actor' => $epoch->actor,
            'osAccount' => $epoch->osAccount,
            'previousState' => $epoch->previousState->value,
        ]);
        try {
            AuditChainKey::activate($this->siteDir, $newKey);
        } catch (\RuntimeException $failure) {
            throw new AuditChainActivationException(
                $epoch,
                sprintf('audit-chain.%s.key', $epoch->keyId),
                $failure,
            );
        }

        return $epoch;
    }

    /**
     * @param array<string, mixed>|false $last
     */
    private function assess(
        AuditChainRows $rows,
        AuditChainHistory $history,
        string $key,
        bool $noAnchor,
        string $anchorId,
        string $anchorChain,
        string $anchorMac,
        array|false $last,
    ): AuditChainState {
        if ($key === '') {
            return AuditChainState::KeyMissing;
        }
        if ($noAnchor) {
            return AuditChainState::AnchorMissing;
        }
        if (!AuditChain::anchorIsValid($anchorId, $anchorChain, $anchorMac, AuditChain::anchorKey($key, $history->latest()->mac ?? ''))) {
            return AuditChainState::AnchorInvalid;
        }
        $lastId = self::text($last === false ? '0' : ($last['link_pos'] ?? $last['log_id']));
        if ($anchorId !== '0' && ($lastId !== $anchorId || self::text($last === false ? null : $last['chain']) !== $anchorChain)) {
            return AuditChainState::TailMissing;
        }
        if ($anchorId === '0' && $last !== false) {
            return AuditChainState::TailMissing;
        }
        $lastRowId = self::text($last === false ? '0' : $last['log_id']);
        if ($anchorId !== '0') {
            $present = $this->conn->fetchOne('SELECT id FROM log WHERE id = ?', [$anchorId]);
            if ($present === false) {
                return AuditChainState::TailMissing;
            }
            if ($lastRowId !== $anchorId && $this->conn->fetchOne('SELECT id FROM log WHERE id = ?', [$lastRowId]) === false) {
                return AuditChainState::TailMissing;
            }
        }
        if ($history->hasOpenTampering()) {
            return AuditChainState::ChainDamaged;
        }
        $found = AuditChainReader::failuresSince($rows, $history->start(count($history->epochs)), $key, $history);

        return $found === [] ? AuditChainState::Verified : AuditChainState::ChainDamaged;
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '';
    }
}
