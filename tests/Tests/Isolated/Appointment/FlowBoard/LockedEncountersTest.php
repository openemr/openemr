<?php

/**
 * Isolated LockedEncounters Test
 *
 * The Flow Board's ESign lock lookup in bounded batches: each query carries at most one
 * batch of encounter IDs, and locked IDs from every batch are kept.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\FlowBoard;

use OpenEMR\Appointment\FlowBoard\LockedEncounters;
use PHPUnit\Framework\TestCase;

final class LockedEncountersTest extends TestCase
{
    private const LOCK = 1;

    public function testNoEncounterIdsIssueNoQuery(): void
    {
        $queries = [];
        $locked = (new LockedEncounters(self::LOCK, function (string $sql, array $binds) use (&$queries): array {
            $queries[] = [$sql, $binds];
            return [];
        }))->find([]);

        $this->assertSame([], $locked);
        $this->assertSame([], $queries);
    }

    public function testReturnsOnlyNumericLockedIds(): void
    {
        $queries = [];
        $locked = (new LockedEncounters(self::LOCK, function (string $sql, array $binds) use (&$queries): array {
            $queries[] = [$sql, $binds];
            return [
                ['tid' => '9'],
                ['tid' => 7],
                ['tid' => 'not a number'],
                ['tid' => null],
            ];
        }))->find([7, 9, 11]);

        $this->assertSame([9 => true, 7 => true], $locked);
        $this->assertCount(1, $queries);
        [$sql, $binds] = $queries[0];
        $this->assertSame([self::LOCK, 7, 9, 11], $binds);
        $this->assertStringContainsString('esign_signatures', $sql);
        $this->assertStringContainsString("`table` = 'form_encounter'", $sql);
        $this->assertSame(count($binds), substr_count($sql, '?'));
    }

    public function testLargeIdSetsAreQueriedInBatches(): void
    {
        $ids = range(1, LockedEncounters::BATCH_SIZE * 2 + 201);
        $queries = [];
        $locked = (new LockedEncounters(self::LOCK, function (string $sql, array $binds) use (&$queries): array {
            $queries[] = [$sql, $binds];
            $batch = array_slice($binds, 1);
            return [
                ['tid' => (string) $batch[0]],
                ['tid' => (string) $batch[count($batch) - 1]],
            ];
        }))->find($ids);

        $this->assertCount(3, $queries);
        $this->assertSame(
            [LockedEncounters::BATCH_SIZE, LockedEncounters::BATCH_SIZE, 201],
            array_map(static fn (array $query): int => count($query[1]) - 1, $queries)
        );
        foreach ($queries as [$sql, $binds]) {
            $this->assertSame(self::LOCK, $binds[0]);
            $this->assertSame(count($binds), substr_count($sql, '?'));
        }
        $this->assertSame([
            1 => true,
            500 => true,
            501 => true,
            1000 => true,
            1001 => true,
            1201 => true,
        ], $locked);
    }

    public function testABatchBoundaryDoesNotIssueAnEmptyQuery(): void
    {
        $queries = [];
        (new LockedEncounters(self::LOCK, function (string $sql, array $binds) use (&$queries): array {
            $queries[] = [$sql, $binds];
            return [];
        }))->find(range(1, LockedEncounters::BATCH_SIZE * 2));

        $this->assertCount(2, $queries);
    }
}
