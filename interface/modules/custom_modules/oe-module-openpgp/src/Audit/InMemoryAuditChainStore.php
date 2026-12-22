<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Audit;

final class InMemoryAuditChainStore implements AuditChainStoreInterface
{
    /** @var list<AuditChainEntry> */
    private array $rows = [];

    public function last(): ?AuditChainEntry
    {
        if ($this->rows === []) {
            return null;
        }
        return $this->rows[array_key_last($this->rows)];
    }

    public function append(string $prevHash, string $payload, string $entryHash): AuditChainEntry
    {
        $entry = new AuditChainEntry(count($this->rows) + 1, $prevHash, $payload, $entryHash);
        $this->rows[] = $entry;
        return $entry;
    }

    public function all(): array
    {
        return $this->rows;
    }

    public function replacePayload(int $id, string $payload): void
    {
        foreach ($this->rows as $i => $entry) {
            if ($entry->id === $id) {
                $this->rows[$i] = new AuditChainEntry(
                    $entry->id,
                    $entry->prevHash,
                    $payload,
                    $entry->entryHash,
                    $entry->siteSignature,
                );
            }
        }
    }

    public function attachSignature(int $id, string $signature): void
    {
        foreach ($this->rows as $i => $entry) {
            if ($entry->id === $id) {
                $this->rows[$i] = new AuditChainEntry(
                    $entry->id,
                    $entry->prevHash,
                    $entry->payload,
                    $entry->entryHash,
                    $signature,
                );
            }
        }
    }
}
