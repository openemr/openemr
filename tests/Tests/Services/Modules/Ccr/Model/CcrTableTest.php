<?php

/**
 * Regression tests for GHSA-86hf-j825-r56h: approving a CCR import updates
 * patient_data columns named by the posted keys. A key naming a real column
 * updates it, and a key carrying SQL instead of a column name is skipped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Ccr\Model;

use Ccr\Model\CcrTable;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class CcrTableTest extends TestCase
{
    private const PATIENT = 991638001;

    protected function setUp(): void
    {
        $this->cleanTestRecords();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_data` (`pid`, `fname`, `lname`) VALUES (?, ?, ?)',
            [self::PATIENT, 'Original', 'Patient'],
        );
    }

    protected function tearDown(): void
    {
        $this->cleanTestRecords();
    }

    public function testApprovalUpdatesANamedPatientDataColumn(): void
    {
        (new CcrTable())->insertApprovedData($this->approval([
            'patient_data-fname-sel' => 'update',
            'patient_data-fname' => 'Imported',
        ]));

        self::assertSame('Imported', $this->column('fname'));
    }

    public function testApprovalSkipsAKeyThatIsNotAColumnName(): void
    {
        $key = 'patient_data-lname=UPPER(lname),fname';

        (new CcrTable())->insertApprovedData($this->approval([
            $key . '-sel' => 'update',
            $key => 'Imported',
        ]));

        self::assertSame('Original', $this->column('fname'));
        self::assertSame('Patient', $this->column('lname'));
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, int|string>
     */
    private function approval(array $fields): array
    {
        return ['pid' => self::PATIENT, 'document_id' => 0, 'amid' => 0] + $fields;
    }

    private function column(string $column): string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT ' . escape_sql_column_name($column, ['patient_data']) . ' FROM `patient_data` WHERE `pid` = ?',
            $column,
            [self::PATIENT],
        );
        self::assertIsString($value);
        return $value;
    }

    private function cleanTestRecords(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PATIENT]);
    }
}
