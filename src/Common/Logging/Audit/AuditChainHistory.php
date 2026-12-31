<?php

/**
 * The epochs of an audit chain and the key that checks each one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

/**
 * Epoch 0 is the original chain. Each record opens the next epoch with
 * the audit rows after the id it names.
 */
final readonly class AuditChainHistory
{
    private const string DIGEST_SQL = <<<'SQL'
        SELECT
            c.log_id,
            c.checksum,
            c.checksum_api,
            c.version,
            c.chain,
            k.chain AS link
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id
        WHERE c.log_id > ? AND c.log_id <= ? AND c.chain IS NOT NULL AND c.chain <> ''
        ORDER BY c.log_id ASC LIMIT 1000
        SQL;

    /**
     * @param list<AuditChainEpoch> $epochs
     * @param list<string> $keys indexed by epoch number, empty when unknown
     * @param list<AuditChainFailureItem> $problems
     */
    private function __construct(
        public array $epochs,
        private array $keys,
        public array $problems,
    ) {
    }

    /**
     * @param \Closure(string): string $lookup returns the key for a fingerprint, or ''
     */
    public static function load(AuditChainRows $rows, string $currentKey, \Closure $lookup): self
    {
        $currentId = AuditChainEpoch::keyId($currentKey);
        $find = static fn (string $id): string => $id === '' ? '' : ($id === $currentId ? $currentKey : $lookup($id));

        $epochs = [];
        $keys = [];
        $problems = [];
        $lastId = 0;
        $lastEpochNo = 0;
        foreach ($rows->many(AuditChainEpoch::SELECT_SQL, []) as $row) {
            $epoch = AuditChainEpoch::fromRow($row);
            $number = count($epochs) + 1;
            $canonicalNum = $epoch !== null && ctype_digit($epoch->number) && ($epoch->number === '0' || !str_starts_with($epoch->number, '0'));
            $epochNum = $canonicalNum ? (int) $epoch->number : 0;
            if ($epoch === null || !$canonicalNum || $epochNum !== $lastEpochNo + 1 || (int) $epoch->afterLogId <= $lastId) {
                $problems[] = new AuditChainFailureItem(AuditChainFailure::Epoch, $epoch->afterLogId ?? '');
                if ($epoch === null || (int) $epoch->afterLogId <= $lastId) {
                    continue;
                }
            }
            $lastEpochNo = $epochNum > $lastEpochNo ? $epochNum : $lastEpochNo + 1;
            $lastId = (int) $epoch->afterLogId;
            if ($number === 1) {
                $keys[0] = $find($epoch->previousKeyId);
            }
            $key = $find($epoch->keyId);
            if (!self::sound($epoch, $key, $keys[$number - 1], $epochs[$number - 2] ?? null)) {
                $problems[] = new AuditChainFailureItem(AuditChainFailure::Epoch, $epoch->afterLogId);
            }
            $epochs[] = $epoch;
            $keys[$number] = $key;
        }
        if ($epochs === []) {
            return new self([], [$currentKey], $problems);
        }

        if ($keys[count($epochs)] !== $currentKey && $problems === [] && $currentKey !== '') {
            // The caller passes the key of the newest epoch whenever it has it.
            $problems[] = new AuditChainFailureItem(AuditChainFailure::Epoch, $epochs[count($epochs) - 1]->afterLogId);
        }

        // Only a restart may close an epoch whose key is gone.
        foreach ($epochs as $index => $epoch) {
            if ($keys[$index] === '' && $epoch->kind === AuditChainEpochKind::Rotation && !self::closedByRestart($epochs, $index + 1)) {
                $problems[] = new AuditChainFailureItem(AuditChainFailure::RetiredKey, $epoch->afterLogId);
            }
        }

        return new self($epochs, array_values($keys), $problems);
    }

    /**
     * True when any tampering problem remains open after the latest valid Restart epoch.
     * Gaps closed by an earlier restart stay in $this->problems for the report
     * without blocking later key rotations.
     */
    public function hasOpenTampering(): bool
    {
        $problemIds = [];
        foreach ($this->problems as $problem) {
            if ($problem->id !== '') {
                $problemIds[$problem->id] = true;
            }
        }
        $latestRestartAfter = -1;
        foreach ($this->epochs as $epoch) {
            if ($epoch->kind === AuditChainEpochKind::Restart && !isset($problemIds[$epoch->afterLogId])) {
                $latestRestartAfter = (int) $epoch->afterLogId;
            }
        }
        foreach ($this->problems as $problem) {
            if (!$problem->kind->isTampering()) {
                continue;
            }
            if ($latestRestartAfter >= 0 && ctype_digit($problem->id) && (int) $problem->id < $latestRestartAfter) {
                continue;
            }

            return true;
        }

        return false;
    }

    public function isEmpty(): bool
    {
        return $this->epochs === [];
    }

    public function latest(): ?AuditChainEpoch
    {
        return $this->epochs === [] ? null : $this->epochs[count($this->epochs) - 1];
    }

    public function indexAt(string $logId): int
    {
        $index = 0;
        foreach ($this->epochs as $position => $epoch) {
            if ((int) $epoch->afterLogId >= (int) $logId) {
                break;
            }
            $index = $position + 1;
        }

        return $index;
    }

    public function key(int $index): string
    {
        return $this->keys[$index] ?? '';
    }

    public function start(int $index): string
    {
        $epoch = $this->epochs[$index - 1] ?? null;

        return $epoch === null ? '0' : (string) ((int) $epoch->afterLogId + 1);
    }

    public function seed(int $index): string
    {
        return $this->epochs[$index - 1]->mac ?? AuditChain::genesis();
    }

    /**
     * @return list<string>
     */
    public function earlierKeys(int $index): array
    {
        return array_values(array_filter(array_slice($this->keys, 0, $index), static fn (string $key): bool => $key !== ''));
    }

    /**
     * Digest of every stored link and seal in an epoch through $until.
     *
     * @return array{string, string} the digest and the number of rows
     */
    public static function digest(AuditChainRows $rows, ?AuditChainEpoch $opened, string $until): array
    {
        $hash = hash_init('sha3-512');
        hash_update($hash, $opened === null ? AuditChain::genesis() : $opened->digest() . $opened->previousSignature . $opened->mac);
        $cursor = $opened->afterLogId ?? '0';
        $count = 0;
        do {
            $batch = $rows->many(self::DIGEST_SQL, [$cursor, $until]);
            foreach ($batch as $row) {
                $values = [];
                foreach (['log_id', 'checksum', 'checksum_api', 'version', 'chain', 'link'] as $column) {
                    $value = $row[$column] ?? null;
                    $values[] = is_int($value) || is_string($value) ? (string) $value : '';
                }
                hash_update($hash, AuditChain::boundedChecksum($values));
                $count++;
                $cursor = $values[0];
            }
        } while (count($batch) === 1000);

        return [hash_final($hash), (string) $count];
    }

    /**
     * True when the epoch this record closed still holds what it held then.
     */
    public function closedEpochUnchanged(AuditChainRows $rows, int $index): bool
    {
        $closing = $this->epochs[$index];
        [$digest, $count] = self::digest($rows, $this->epochs[$index - 1] ?? null, $closing->afterLogId);

        return $digest === $closing->previousDigest && $count === $closing->previousRows;
    }

    private static function sound(AuditChainEpoch $epoch, string $key, string $previousKey, ?AuditChainEpoch $before): bool
    {
        if ($key !== '' && !$epoch->verifies($key)) {
            return false;
        }
        if ($epoch->kind === AuditChainEpochKind::Restart) {
            return $epoch->previousState !== AuditChainState::Verified;
        }
        if ($epoch->previousState !== AuditChainState::Verified || ($before !== null && $before->keyId !== $epoch->previousKeyId)) {
            return false;
        }

        return $previousKey === '' || $epoch->handoverVerifies($previousKey);
    }

    /**
     * @param list<AuditChainEpoch> $epochs
     */
    private static function closedByRestart(array $epochs, int $from): bool
    {
        foreach (array_slice($epochs, $from) as $epoch) {
            if ($epoch->kind === AuditChainEpochKind::Restart) {
                return true;
            }
        }

        return false;
    }
}
