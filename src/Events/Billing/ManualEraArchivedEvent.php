<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

/** A manual upload has parsed successfully and its original is available for check selection. */
final class ManualEraArchivedEvent extends Event
{
    public const EVENT_NAME = 'billing.manual_era.archived';

    /** @var list<array{string,string}>|null */
    private ?array $invoiceMatches = null;

    public function __construct(
        public readonly string $filenameStem,
        public readonly string $sha256,
        public readonly int $claimCount,
    ) {
    }

    /**
     * Supply the complete list of local invoice matches for display. This has no effect on posting.
     *
     * @param list<array{mixed,mixed}> $matches local patient and encounter IDs
     */
    public function setInvoiceMatches(array $matches): void
    {
        $pairs = [];
        foreach ($matches as [$pid, $encounter]) {
            if (!is_int($pid) || $pid <= 0 || !is_int($encounter) || $encounter <= 0) {
                throw new \InvalidArgumentException('Invoice matches require positive patient and encounter IDs.');
            }
            $pairs[] = [(string) $pid, (string) $encounter];
        }
        $this->invoiceMatches = $pairs;
    }

    /** @return list<array{string,string}>|null */
    public function getInvoiceMatches(): ?array
    {
        return $this->invoiceMatches;
    }
}
