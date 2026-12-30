<?php

/**
 * LockedEncounters Database Test
 *
 * The Flow Board's ESign lock lookup against the database: locked encounter IDs are found
 * across more than one query batch, and rows for other tables or unlocked signatures are not.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment\FlowBoard;

use ESign\SignatureIF;
use OpenEMR\Appointment\FlowBoard\LockedEncounters;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/library/ESign/SignatureIF.php';

final class LockedEncountersDatabaseTest extends TestCase
{
    /** Marks the fixture rows, so cleanup removes only those. */
    private const MARKER = 'flow-board-locked-encounters-test';

    /** Encounter IDs no real row uses. */
    private const FIRST_ID = 890000001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testFindsLockedIdsAcrossBatches(): void
    {
        $ids = range(self::FIRST_ID, self::FIRST_ID + LockedEncounters::BATCH_SIZE + 1);
        $lockedIds = [
            $ids[0],
            $ids[LockedEncounters::BATCH_SIZE - 1],
            $ids[LockedEncounters::BATCH_SIZE],
            $ids[array_key_last($ids)],
        ];
        $this->insertSignatures($lockedIds, 'form_encounter', SignatureIF::ESIGN_LOCK);
        $this->insertSignatures([$ids[1]], 'form_encounter', SignatureIF::ESIGN_NOLOCK);
        $this->insertSignatures([$ids[2]], 'forms', SignatureIF::ESIGN_LOCK);
        $this->insertSignatures([self::FIRST_ID + 1000], 'form_encounter', SignatureIF::ESIGN_LOCK);

        $locked = (new LockedEncounters(SignatureIF::ESIGN_LOCK))->find($ids);

        $expected = array_fill_keys($lockedIds, true);
        ksort($locked);
        ksort($expected);
        $this->assertSame($expected, $locked);
    }

    /**
     * @param non-empty-list<int> $ids
     */
    private function insertSignatures(array $ids, string $table, int $isLock): void
    {
        $rows = [];
        $binds = [];
        foreach ($ids as $tid) {
            $rows[] = "(?, ?, 1, NOW(), ?, '', ?)";
            array_push($binds, $tid, $table, $isLock, self::MARKER);
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO esign_signatures (tid, `table`, uid, datetime, is_lock, hash, signature_hash) VALUES '
                . implode(', ', $rows),
            $binds
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM esign_signatures WHERE signature_hash = ?',
            [self::MARKER]
        );
    }
}
