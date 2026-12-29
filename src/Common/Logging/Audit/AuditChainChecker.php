<?php

/**
 * Walks chained audit checksums and reports the first break in each gap.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

final class AuditChainChecker
{
    private const int MESSAGE_LIMIT = 20;

    private int $omitted = 0;

    private bool $truncated = false;

    /** @var list<AuditChainFailureItem> */
    private array $failures = [];

    public function __construct(private string $previous, private readonly string $key)
    {
    }

    public function add(string $logId, string $checksum, ?string $chain, string $checksumApi = ''): void
    {
        if ($chain === null || $chain === '') {
            $this->note(AuditChainFailure::Missing, $logId);

            return;
        }

        $expected = AuditChain::link($this->previous, $logId, $checksum, $this->key, $checksumApi);
        if (strlen($expected) !== strlen($chain) || !hash_equals($expected, $chain)) {
            $this->note(AuditChainFailure::Break, $logId);
        }
        $this->previous = $chain;
    }

    /**
     * The stored checksum does not match the log or api_log columns.
     */
    public function rejectContent(string $logId): void
    {
        $this->note(AuditChainFailure::Content, $logId);
    }

    /**
     * A row stored while the chain was busy, not linked yet.
     */
    public function checkDeferred(string $logId, string $checksum, string $seal, string $checksumApi = ''): void
    {
        if (!hash_equals(AuditChain::deferredSeal($logId, $checksum, $this->key, $checksumApi), $seal)) {
            $this->note(AuditChainFailure::Break, $logId);
        }
    }

    /**
     * The walk stopped before the last chained row in the window.
     */
    public function unfinished(): void
    {
        $this->truncated = true;
    }

    /**
     * The anchor names the newest chained row. A missing or different row
     * means that newest record was removed or rewritten.
     */
    public static function anchorDeleted(string $anchorLogId, string $anchorChain, ?string $rowChain): bool
    {
        if ($anchorLogId === '' || $anchorLogId === '0') {
            return false;
        }
        if ($rowChain === null || $rowChain === '') {
            return true;
        }
        if (strlen($anchorChain) !== strlen($rowChain)) {
            return true;
        }

        return !hash_equals($anchorChain, $rowChain);
    }

    /**
     * How many gap rows the report can still accept, plus one so the
     * next row sets the omitted marker instead of loading the whole table.
     */
    public function remaining(): int
    {
        $unused = self::MESSAGE_LIMIT - count($this->failures);
        if ($unused < 0) {
            $unused = 0;
        }

        return $unused + 1;
    }

    /**
     * @return list<AuditChainFailureItem>
     */
    public function failures(): array
    {
        $items = $this->failures;
        if ($this->truncated) {
            $items[] = new AuditChainFailureItem(AuditChainFailure::Truncated);
        }
        if ($this->omitted > 0) {
            $items[] = new AuditChainFailureItem(AuditChainFailure::Omitted);
        }

        return $items;
    }

    private function note(AuditChainFailure $kind, string $logId): void
    {
        if (count($this->failures) >= self::MESSAGE_LIMIT) {
            $this->omitted++;

            return;
        }
        $this->failures[] = new AuditChainFailureItem($kind, $logId);
    }
}
