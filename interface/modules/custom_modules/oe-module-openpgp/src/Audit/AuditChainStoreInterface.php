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

interface AuditChainStoreInterface
{
    public function last(): ?AuditChainEntry;

    public function append(string $prevHash, string $payload, string $entryHash): AuditChainEntry;

    /**
     * @return list<AuditChainEntry>
     */
    public function all(): array;

    public function replacePayload(int $id, string $payload): void;

    public function attachSignature(int $id, string $signature): void;
}
