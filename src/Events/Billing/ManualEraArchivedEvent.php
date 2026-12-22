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

    /** @param list<array{string,string}> $invoiceMatches Native display matches. */
    public function __construct(
        public readonly string $filenameStem,
        public readonly string $sha256,
        public readonly int $claimCount,
        private array $invoiceMatches,
    ) {
    }

    /**
     * Supply the complete list of local invoice matches for display. This has no effect on posting.
     *
     * @param list<array{mixed,mixed}> $matches local patient and encounter IDs
     */
    public function setInvoiceMatches(array $matches): void
    {
        $this->invoiceMatches = self::normalizeMatches($matches);
    }

    /** @param list<array{mixed,mixed}> $matches */
    public function addInvoiceMatches(array $matches): void
    {
        $this->invoiceMatches = [...$this->invoiceMatches, ...self::normalizeMatches($matches)];
    }

    /**
     * @param list<array{mixed,mixed}> $matches
     * @return list<array{string,string}>
     */
    private static function normalizeMatches(array $matches): array
    {
        $pairs = [];
        foreach ($matches as [$pid, $encounter]) {
            if (!is_int($pid) || $pid <= 0 || !is_int($encounter) || $encounter <= 0) {
                throw new \InvalidArgumentException('Invoice matches require positive patient and encounter IDs.');
            }
            $pairs[] = [(string) $pid, (string) $encounter];
        }
        return $pairs;
    }

    /** @return list<array{string,string}> */
    public function getInvoiceMatches(): array
    {
        return $this->invoiceMatches;
    }
}
