<?php

/**
 * In-memory transfer audit store for isolated tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final class InMemoryTransferAuditRepository implements TransferAuditRepositoryInterface
{
    /** @var list<TransferAuditRecord> */
    private array $records = [];

    private int $nextId = 1;

    public function record(TransferAuditRecord $record): int
    {
        $this->records[] = $record;
        return $this->nextId++;
    }

    /**
     * @return list<TransferAuditRecord>
     */
    public function all(): array
    {
        return $this->records;
    }
}
