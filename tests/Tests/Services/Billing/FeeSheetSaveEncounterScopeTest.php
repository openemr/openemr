<?php

/**
 * Database-backed tests that a fee sheet save changes only its own visit's billing lines.
 *
 * A fee sheet page drawn for one encounter posts that encounter's billing line
 * ids. If the session has moved to another encounter of the same patient since
 * (another visit opened, the Billing Manager's Misc Billing Options link), the
 * save runs for the new encounter and must not touch the old one's lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\FeeSheet;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../../../library/FeeSheet.class.php';

final class FeeSheetSaveEncounterScopeTest extends TestCase
{
    // Not a real patient or encounter, so the test owns its billing rows.
    private const PID = 987650;
    private const THIS_ENCOUNTER = 987651;
    private const OTHER_ENCOUNTER = 987652;

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
    }

    private function billingLine(int $encounter, string $justify, int $units): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, provider_id, authorized, encounter, billed, activity, units, fee, justify)'
            . " VALUES (NOW(), 'CPT4', '99214', ?, 1, 1, ?, 0, 1, ?, '100.00', ?)",
            [self::PID, $encounter, $units, $justify]
        );
    }

    /**
     * A FeeSheet for THIS_ENCOUNTER without its constructor, which needs a session and globals.
     */
    private function feeSheet(): FeeSheet
    {
        $fs = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $fs->pid = self::PID;
        $fs->encounter = self::THIS_ENCOUNTER;
        return $fs;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function save(array $line): void
    {
        $bill = [['code_type' => 'CPT4', 'code' => '99214', 'auth' => '1'] + $line];
        $prod = [];
        $this->feeSheet()->save($bill, $prod);
    }

    private function column(int $id, string $column): string
    {
        $value = QueryUtils::fetchSingleValue("SELECT `$column` FROM billing WHERE id = ?", $column, [$id]);
        $this->assertTrue(is_scalar($value), "billing.$column of line $id");
        return (string) $value;
    }

    public function testSaveUpdatesItsOwnEncountersLine(): void
    {
        $id = $this->billingLine(self::THIS_ENCOUNTER, '', 1);

        $this->save(['id' => $id, 'units' => '2', 'justify' => 'ICD10|D46.9']);

        $this->assertSame('2', $this->column($id, 'units'));
        $this->assertSame('ICD10|D46.9:', $this->column($id, 'justify'));
    }

    public function testSaveLeavesAnotherEncountersLineAlone(): void
    {
        $other = $this->billingLine(self::OTHER_ENCOUNTER, 'ICD10|D46.9:', 3);

        // The stale form's line: the other encounter's id with this encounter's empty justify.
        $this->save(['id' => $other, 'units' => '1', 'justify' => '']);

        $this->assertSame('3', $this->column($other, 'units'));
        $this->assertSame('ICD10|D46.9:', $this->column($other, 'justify'));
    }

    public function testDeleteLeavesAnotherEncountersLineActive(): void
    {
        $other = $this->billingLine(self::OTHER_ENCOUNTER, 'ICD10|D46.9:', 1);

        $this->save(['id' => $other, 'del' => '1']);

        $this->assertSame('1', $this->column($other, 'activity'));
    }

    public function testDeleteRemovesItsOwnEncountersLine(): void
    {
        $id = $this->billingLine(self::THIS_ENCOUNTER, '', 1);

        $this->save(['id' => $id, 'del' => '1']);

        $this->assertSame('0', $this->column($id, 'activity'));
    }
}
