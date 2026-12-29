<?php

/**
 * Records the importer's calls instead of touching a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\DemoSeed;

use OpenEMR\DemoSeed\Import\ImportDatabase;
use OpenEMR\DemoSeed\Import\ImportException;

/**
 * Records the importer's calls instead of touching a database.
 */
final class RecordingImportDatabase extends ImportDatabase
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @param array<string, list<int>> $pidsByReferrerId what the database
     *        holds after the import
     */
    public function __construct(
        private readonly bool $locked = false,
        private readonly bool $failRestore = false,
        private readonly int $maxPid = 0,
        private readonly array $pidsByReferrerId = [],
    ) {
    }

    public function maxPid(): int
    {
        return $this->maxPid;
    }

    public function pidsWithReferrerId(string $referrerId): array
    {
        return $this->pidsByReferrerId[$referrerId] ?? [];
    }

    public function assignPatientUuid(int $pid): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $pid);
    }

    public function lockImports(): void
    {
        $this->calls[] = 'lock';
        if ($this->locked) {
            throw new ImportException('Another run of the loader is importing into this database; wait for it to finish');
        }
    }

    public function unlockImports(): void
    {
        $this->calls[] = 'unlock';
    }

    public function disableAuditLog(): array
    {
        $this->calls[] = 'disable';
        return ['enable_auditlog' => '1'];
    }

    public function restoreAuditLog(array $previous): void
    {
        $this->calls[] = 'restore';
        if ($this->failRestore) {
            throw new \RuntimeException('restore failed');
        }
    }

    public function populateMissingUuids(): void
    {
        $this->calls[] = 'uuids';
    }
}
