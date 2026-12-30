<?php

/**
 * Finds which encounters on the Flow Board have an ESign lock, for the lock icon.
 *
 * Encounter IDs are looked up in batches so no query carries an unbounded number of
 * bound parameters.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LockedEncounters
{
    /**
     * Most encounter IDs sent in one query, keeping each statement well below
     * database placeholder and packet limits.
     */
    public const int BATCH_SIZE = 500;

    /** @var Closure(string, list<int>): list<array<mixed>> */
    private Closure $fetchRecords;

    /**
     * @param int $lockValue the esign_signatures.is_lock value that marks an encounter locked
     *                        (SignatureIF::ESIGN_LOCK)
     * @param callable(string, list<int>): list<array<mixed>>|null $fetchRecords
     */
    public function __construct(
        private int $lockValue,
        ?callable $fetchRecords = null,
    ) {
        $this->fetchRecords = Closure::fromCallable($fetchRecords ?? QueryUtils::fetchRecords(...));
    }

    /**
     * The encounter IDs that have an ESign lock, as keys for an isset() check per board row.
     *
     * @param list<int> $encounterIds
     * @return array<int, true>
     */
    public function find(array $encounterIds): array
    {
        $locked = [];
        foreach (array_chunk($encounterIds, self::BATCH_SIZE) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $sql = <<<SQL
                SELECT DISTINCT tid
                FROM esign_signatures
                WHERE `table` = 'form_encounter' AND is_lock = ?
                  AND tid IN ($placeholders)
                SQL;
            foreach (($this->fetchRecords)($sql, [$this->lockValue, ...$batch]) as $row) {
                $tid = $row['tid'] ?? null;
                if (is_numeric($tid)) {
                    $locked[(int) $tid] = true;
                }
            }
        }
        return $locked;
    }
}
