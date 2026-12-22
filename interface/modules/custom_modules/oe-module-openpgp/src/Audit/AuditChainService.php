<?php

/**
 * SHA3-512 hash chain over module audit payloads. Signing is periodic, never per entry PIN.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Audit;

final class AuditChainService
{
    public const GENESIS = '00000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        private readonly AuditChainStoreInterface $store,
    ) {
    }

    public function append(string $payload): AuditChainEntry
    {
        $prev = $this->store->last();
        $prevHash = $prev === null ? self::GENESIS : $prev->entryHash;
        $entryHash = $this->hash($prevHash, $payload);
        return $this->store->append($prevHash, $payload, $entryHash);
    }

    public function verify(): bool
    {
        $prevHash = self::GENESIS;
        foreach ($this->store->all() as $entry) {
            if (!hash_equals($prevHash, $entry->prevHash)) {
                return false;
            }
            $expected = $this->hash($entry->prevHash, $entry->payload);
            if (!hash_equals($expected, $entry->entryHash)) {
                return false;
            }
            $prevHash = $entry->entryHash;
        }
        return true;
    }

    public function hash(string $prevHash, string $payload): string
    {
        return hash('sha3-512', $prevHash . '|' . $payload);
    }
}
