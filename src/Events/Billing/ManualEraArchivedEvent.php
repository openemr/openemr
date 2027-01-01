<?php

/**
 * Expose archived ERA metadata and invoice matches to review listeners.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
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
            $patientId = self::positiveId($pid);
            $encounterId = self::positiveId($encounter);
            if ($patientId === null || $encounterId === null) {
                // Core preserves some payer-supplied IDs verbatim. Allow only the exact original pair.
                if (is_string($pid) && is_string($encounter) && in_array([$pid, $encounter], $this->nativeMatches, true)) {
                    $pairs[] = [$pid, $encounter];
                    continue;
                }
                throw new \InvalidArgumentException('Invoice matches require positive patient and encounter IDs.');
            }
            $pairs[] = [$patientId, $encounterId];
        }
        return $pairs;
    }

    private static function positiveId(mixed $id): ?string
    {
        if (is_int($id)) {
            return $id > 0 ? (string) $id : null;
        }
        return is_string($id) && ctype_digit($id) && trim($id, '0') !== '' ? $id : null;
    }

    /** @return list<array{string,string}> */
    public function getInvoiceMatches(): array
    {
        return $this->invoiceMatches;
    }
}
