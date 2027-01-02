<?php

/**
 * One finding from an audit chain check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

final readonly class AuditChainFailureItem
{
    public function __construct(
        public AuditChainFailure $kind,
        public string $id = '',
        public int $count = 0,
        public ?AuditChainEpoch $epoch = null,
    ) {
    }

    /**
     * The translated sentence the tamper report shows.
     */
    public function message(): string
    {
        $id = $this->id;
        $at = $this->epoch->createdAt ?? '';
        $actor = $this->epoch->actor ?? '';
        $reason = $this->epoch->reason ?? '';
        $state = $this->epoch?->previousState->value ?? '';
        $last = $this->epoch->previousLogId ?? '';

        return match ($this->kind) {
            AuditChainFailure::Break => sprintf(xl('Audit log %s does not continue the chain.'), $id),
            AuditChainFailure::Content => sprintf(xl('Audit log %s does not match its stored row.'), $id),
            AuditChainFailure::Missing => sprintf(xl('Audit log %s has no chain value.'), $id),
            AuditChainFailure::Anchor => xl('The chain anchor is missing, invalid, or does not match the newest audit record. Later records may have been deleted.'),
            AuditChainFailure::Upgrade => xl('Run the database upgrade before checking the audit chain.'),
            AuditChainFailure::Key => xl('The audit chain key is not available, so chained rows were not checked. See Documentation/audit-chain-key.md.'),
            AuditChainFailure::Omitted => xl('Further chain breaks were omitted.'),
            AuditChainFailure::Read => xl('The audit chain could not be read.'),
            AuditChainFailure::Truncated => xl('The audit chain report stopped before the end of this date range.'),
            AuditChainFailure::Checksum => sprintf(xl('Audit records stored with a checksum and no chain link: %1$s, starting at audit log %2$s.'), $this->count, $id),
            AuditChainFailure::Deferred => sprintf(xl('Audit records stored while the chain was busy and not linked yet: %1$s, starting at audit log %2$s.'), $this->count, $id),
            AuditChainFailure::Epoch => sprintf(xl('The audit chain restart or key rotation record after audit log %s is invalid, or the records it closed have changed.'), $id),
            AuditChainFailure::Restart, AuditChainFailure::EarlierRestart => sprintf(
                xl('Audit chain restarted after audit log %1$s on %2$s by %3$s. Reason: %4$s. Condition found: %5$s. Last earlier chained record: %6$s. The chain does not carry across this point.'),
                $id,
                $at,
                $actor,
                $reason,
                $state,
                $last,
            ),
            AuditChainFailure::Rotation => sprintf(xl('Audit chain key rotated after audit log %1$s on %2$s by %3$s. Reason: %4$s.'), $id, $at, $actor, $reason),
            AuditChainFailure::Unverified => sprintf(xl('Audit records whose chain key is no longer available, so only their checksums were checked: %1$s, starting at audit log %2$s.'), $this->count, $id),
            AuditChainFailure::RetiredKey => sprintf(xl('The key retired by the rotation after audit log %s is missing, so earlier records cannot be fully checked.'), $id),
        };
    }
}
