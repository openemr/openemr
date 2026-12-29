<?php

/**
 * Database test: an auto-filled justification fills a stored blank value and
 * leaves a stored non-blank justification unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use FeeSheet;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../../../library/FeeSheet.class.php';

final class FeeSheetAutoJustificationGuardTest extends TestCase
{
    private const PID = 987660;
    private const ENCOUNTER = 987661;

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
    }

    public function testAutoFilledJustificationFillsOnlyAStoredBlank(): void
    {
        $blank = $this->billingLine('');
        $stored = $this->billingLine('ICD10|E11.9:');

        $this->save([
            ['id' => $blank, 'code_type' => 'CPT4', 'code' => '99213', 'justify' => 'ICD10|I10', 'justify_filled' => true],
            ['id' => $stored, 'code_type' => 'CPT4', 'code' => '99214', 'justify' => 'ICD10|I10', 'justify_filled' => true],
        ]);

        $this->assertSame('ICD10|I10:', $this->justify($blank), 'an auto-filled justification fills a stored blank');
        $this->assertSame('ICD10|E11.9:', $this->justify($stored), 'an auto-filled justification leaves a stored value');
    }

    private function billingLine(string $justify): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, provider_id, authorized, encounter, billed, activity, units, fee, justify)'
            . " VALUES (NOW(), 'CPT4', '99213', ?, 1, 1, ?, 0, 1, 1, '100.00', ?)",
            [self::PID, self::ENCOUNTER, $justify]
        );
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    private function save(array $bill): void
    {
        $fs = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $fs->pid = self::PID;
        $fs->encounter = self::ENCOUNTER;
        $prod = [];
        $fs->save($bill, $prod);
    }

    private function justify(int $id): string
    {
        $value = QueryUtils::fetchSingleValue('SELECT justify FROM billing WHERE id = ?', 'justify', [$id]);
        return is_string($value) ? $value : '';
    }
}
