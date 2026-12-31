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

    /** @var list<array{string,string}> */
    private readonly array $nativeMatches;

    /** @param list<array{string,string}> $invoiceMatches Native display matches. */
    public function __construct(
        public readonly string $filenameStem,
        public readonly string $sha256,
        public readonly int $claimCount,
        private array $invoiceMatches,
    ) {
        $this->nativeMatches = $invoiceMatches;
    }

    /**
     * Supply the complete list of local invoice matches for display. This has no effect on posting.
     *
     * @param list<array{mixed,mixed}> $matches local patient and encounter IDs
     */
    public function setInvoiceMatches(array $matches): void
    {
        $this->invoiceMatches = $this->normalizeMatches($matches);
    }

    /** @param list<array{mixed,mixed}> $matches */
    public function addInvoiceMatches(array $matches): void
    {
        $this->invoiceMatches = [...$this->invoiceMatches, ...$this->normalizeMatches($matches)];
    }

    /**
     * @param list<array{mixed,mixed}> $matches
     * @return list<array{string,string}>
     */
    private function normalizeMatches(array $matches): array
    {
        $pairs = [];
        foreach ($matches as [$pid, $encounter]) {
            if (!self::isPositiveId($pid) || !self::isPositiveId($encounter)) {
                // Core preserves some payer-supplied IDs verbatim. Allow only the exact original pair.
                if (is_string($pid) && is_string($encounter) && in_array([$pid, $encounter], $this->nativeMatches, true)) {
                    $pairs[] = [$pid, $encounter];
                    continue;
                }
                throw new \InvalidArgumentException('Invoice matches require positive patient and encounter IDs.');
            }
            $pairs[] = [(string) $pid, (string) $encounter];
        }
        return $pairs;
    }

    /** @phpstan-assert-if-true int|string $id */
    private static function isPositiveId(mixed $id): bool
    {
        return is_int($id) ? $id > 0 : is_string($id) && ctype_digit($id) && trim($id, '0') !== '';
    }

    /** @return list<array{string,string}> */
    public function getInvoiceMatches(): array
    {
        return $this->invoiceMatches;
    }
}
