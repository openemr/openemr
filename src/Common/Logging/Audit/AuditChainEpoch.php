<?php

/**
 * One signed record that opens a new epoch of the audit chain.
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
 * The record's mac is also the seed the first row of the epoch links
 * from, so removing or altering the record breaks that link.
 */
final readonly class AuditChainEpoch
{
    public const string SELECT_SQL = <<<'SQL'
        SELECT
            epoch_no,
            kind,
            after_log_id,
            created_at,
            actor,
            os_account,
            reason,
            key_id,
            previous_key_id,
            previous_state,
            previous_log_id,
            previous_chain,
            previous_anchor,
            previous_rows,
            previous_digest,
            previous_signature,
            mac
        FROM log_chain_epoch
        ORDER BY epoch_no ASC
        SQL;

    public function __construct(
        public string $number,
        public AuditChainEpochKind $kind,
        public string $afterLogId,
        public string $createdAt,
        public string $actor,
        public string $osAccount,
        public string $reason,
        public string $keyId,
        public string $previousKeyId,
        public AuditChainState $previousState,
        public string $previousLogId,
        public string $previousChain,
        public string $previousAnchor,
        public string $previousRows,
        public string $previousDigest,
        public string $previousSignature = '',
        public string $mac = '',
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $kind = AuditChainEpochKind::tryFrom(self::text($row['kind'] ?? null));
        $state = AuditChainState::tryFrom(self::text($row['previous_state'] ?? null));
        if ($kind === null || $state === null) {
            return null;
        }

        return new self(
            number: self::text($row['epoch_no'] ?? null),
            kind: $kind,
            afterLogId: self::text($row['after_log_id'] ?? null),
            createdAt: self::text($row['created_at'] ?? null),
            actor: self::text($row['actor'] ?? null),
            osAccount: self::text($row['os_account'] ?? null),
            reason: self::text($row['reason'] ?? null),
            keyId: self::text($row['key_id'] ?? null),
            previousKeyId: self::text($row['previous_key_id'] ?? null),
            previousState: $state,
            previousLogId: self::text($row['previous_log_id'] ?? null),
            previousChain: self::text($row['previous_chain'] ?? null),
            previousAnchor: self::text($row['previous_anchor'] ?? null),
            previousRows: self::text($row['previous_rows'] ?? null),
            previousDigest: self::text($row['previous_digest'] ?? null),
            previousSignature: self::text($row['previous_signature'] ?? null),
            mac: self::text($row['mac'] ?? null),
        );
    }

    /**
     * @return array<string, string>
     */
    public function columns(): array
    {
        return [
            'epoch_no' => $this->number,
            'kind' => $this->kind->value,
            'after_log_id' => $this->afterLogId,
            'created_at' => $this->createdAt,
            'actor' => $this->actor,
            'os_account' => $this->osAccount,
            'reason' => $this->reason,
            'key_id' => $this->keyId,
            'previous_key_id' => $this->previousKeyId,
            'previous_state' => $this->previousState->value,
            'previous_log_id' => $this->previousLogId,
            'previous_chain' => $this->previousChain,
            'previous_anchor' => $this->previousAnchor,
            'previous_rows' => $this->previousRows,
            'previous_digest' => $this->previousDigest,
            'previous_signature' => $this->previousSignature,
            'mac' => $this->mac,
        ];
    }

    /**
     * A rotation is also signed with the key it retires, which proves the
     * holder of that key handed the chain over.
     */
    public function signed(string $key, string $previousKey = ''): self
    {
        $digest = $this->digest();
        $previous = $this->kind === AuditChainEpochKind::Rotation
            ? hash_hmac('sha3-512', 'handover|' . $digest, $previousKey)
            : '';

        return new self(
            number: $this->number,
            kind: $this->kind,
            afterLogId: $this->afterLogId,
            createdAt: $this->createdAt,
            actor: $this->actor,
            osAccount: $this->osAccount,
            reason: $this->reason,
            keyId: $this->keyId,
            previousKeyId: $this->previousKeyId,
            previousState: $this->previousState,
            previousLogId: $this->previousLogId,
            previousChain: $this->previousChain,
            previousAnchor: $this->previousAnchor,
            previousRows: $this->previousRows,
            previousDigest: $this->previousDigest,
            previousSignature: $previous,
            mac: self::seal($digest, $previous, $key),
        );
    }

    public function verifies(string $key): bool
    {
        return hash_equals(self::seal($this->digest(), $this->previousSignature, $key), $this->mac);
    }

    public function handoverVerifies(string $previousKey): bool
    {
        return hash_equals(hash_hmac('sha3-512', 'handover|' . $this->digest(), $previousKey), $this->previousSignature);
    }

    public function digest(): string
    {
        return AuditChain::boundedChecksum([
            $this->number,
            $this->kind->value,
            $this->afterLogId,
            $this->createdAt,
            $this->actor,
            $this->osAccount,
            $this->reason,
            $this->keyId,
            $this->previousKeyId,
            $this->previousState->value,
            $this->previousLogId,
            $this->previousChain,
            $this->previousAnchor,
            $this->previousRows,
            $this->previousDigest,
        ]);
    }

    public static function keyId(string $key): string
    {
        return hash('sha256', 'openemr-audit-chain-key-id|' . $key);
    }

    private static function seal(string $digest, string $previous, string $key): string
    {
        return hash_hmac('sha3-512', 'epoch|' . $digest . '|' . $previous, $key);
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '';
    }
}
