<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cda;

use Carecoordination\Model\CarecoordinationTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Cda\CdaTemplateImportDispose;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class CdaImportOptionalListFieldsTest extends TestCase
{
    private const PID = 990654;
    private const EMPTY_OPTION_LISTS = ['drug_form', 'drug_route', 'drug_units', 'outcome'];

    private CdaTemplateImportDispose&MockObject $dispose;
    private CarecoordinationTable&MockObject $carecoordinationTable;
    /** @var array<string, list<array{option_id: int|string, activity: int|string}>> */
    private array $emptyOptionsBefore = [];

    protected function setUp(): void
    {
        $this->assertSame(0, $this->rowsLeft(), 'no rows for the synthetic patient before the test');
        $this->emptyOptionsBefore = $this->emptyListOptions();
        QueryUtils::sqlInsert(
            'INSERT INTO `patient_data` (`pid`, `pubpid`, `fname`, `lname`, `DOB`, `sex`, `street`, `city`, `state`, `postal_code`, `date`)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [self::PID, 'ccda-empty-option-' . self::PID, 'Olive', 'Optionaltest', '1980-05-01', 'Female', '1 Main St', 'Barre', 'VT', '05641']
        );

        $this->dispose = $this->getMockBuilder(CdaTemplateImportDispose::class)
            ->onlyMethods(['insertImportedUser'])
            ->getMock();
        $this->dispose->method('insertImportedUser')->willReturn(1);
        $this->carecoordinationTable = $this->createMock(CarecoordinationTable::class);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `uuid_registry` WHERE `table_name` = 'lists' AND `uuid` IN (SELECT `uuid` FROM `lists` WHERE `pid` = ?)",
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `lists` WHERE `pid` = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `uuid_registry` WHERE `table_name` = 'prescriptions' AND `uuid` IN (SELECT `uuid` FROM `prescriptions` WHERE `patient_id` = ?)",
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `prescriptions` WHERE `patient_id` = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `uuid_registry` WHERE `table_name` = 'patient_data' AND `uuid` IN (SELECT `uuid` FROM `patient_data` WHERE `pid` = ?)",
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PID]);
        $this->restoreEmptyListOptions();

        $this->assertSame(0, $this->rowsLeft(), 'the synthetic rows are removed');
    }

    public function testBlankPrescriptionDoseUnitIsNotAddedAsDrugForm(): void
    {
        $this->dispose->InsertPrescriptions([1 => [
            'begdate' => '2024-01-01',
            'enddate' => '',
            'provider_npi' => '',
            'provider_fname' => '',
            'provider_lname' => '',
            'rate_unit' => '',
            'route' => '',
            'dose_unit' => '',
            'extension' => '',
            'drug_text' => 'C-CDA empty optional dose unit ' . self::PID,
            'rate' => '',
            'dose' => '',
            'indication' => '',
            'prn' => '',
            'drug_code' => '',
        ]], self::PID, $this->carecoordinationTable, 0);

        $form = QueryUtils::fetchSingleValue(
            'SELECT `form` FROM `prescriptions` WHERE `patient_id` = ? AND `drug` = ?',
            'form',
            [self::PID, 'C-CDA empty optional dose unit ' . self::PID]
        );

        $this->assertNull($form, 'a prescription with no dose unit has no form option');
        $this->assertSame($this->emptyOptionsBefore, $this->emptyListOptions());
    }

    public function testBlankMedicalProblemOutcomeIsNotAddedAsAnOption(): void
    {
        $this->dispose->InsertMedicalProblem([1 => [
            'begdate' => '',
            'enddate' => '',
            'resolved' => 0,
            'observation_text' => '',
            'observation' => '',
            'extension' => '',
            'list_code' => 'SNOMED-CT:123456',
            'list_code_text' => 'C-CDA empty optional outcome ' . self::PID,
            'subtype' => '',
        ]], self::PID, $this->carecoordinationTable, 0);

        $outcome = QueryUtils::fetchSingleValue(
            'SELECT `outcome` FROM `lists` WHERE `pid` = ? AND `type` = ? AND `title` = ?',
            'outcome',
            [self::PID, 'medical_problem', 'C-CDA empty optional outcome ' . self::PID]
        );

        $this->assertSame(0, $this->databaseInteger($outcome), 'a medical problem with no outcome uses the empty option');
        $this->assertSame($this->emptyOptionsBefore, $this->emptyListOptions());
    }

    /**
     * @return array<string, list<array{option_id: int|string, activity: int|string}>>
     */
    private function emptyListOptions(): array
    {
        $options = [];
        foreach (self::EMPTY_OPTION_LISTS as $listId) {
            $rows = QueryUtils::fetchRecords(
                'SELECT `option_id`, `activity` FROM `list_options` WHERE `list_id` = ? AND `title` = ? ORDER BY `option_id`',
                [$listId, '']
            );
            $listOptions = [];
            foreach ($rows as $row) {
                $optionId = $row['option_id'] ?? null;
                $activity = $row['activity'] ?? null;
                if ((!is_int($optionId) && !is_string($optionId)) || (!is_int($activity) && !is_string($activity))) {
                    throw new UnexpectedValueException('The empty list option query returned invalid data');
                }

                $listOptions[] = ['option_id' => $optionId, 'activity' => $activity];
            }
            $options[$listId] = $listOptions;
        }

        return $options;
    }

    private function restoreEmptyListOptions(): void
    {
        $currentOptions = $this->emptyListOptions();
        foreach (self::EMPTY_OPTION_LISTS as $listId) {
            $beforeById = [];
            foreach ($this->emptyOptionsBefore[$listId] ?? [] as $option) {
                $beforeById[$option['option_id']] = $option;
            }

            foreach ($currentOptions[$listId] as $option) {
                $optionId = $option['option_id'];
                if (!isset($beforeById[$optionId])) {
                    QueryUtils::sqlStatementThrowException(
                        'DELETE FROM `list_options` WHERE `list_id` = ? AND `option_id` = ?',
                        [$listId, $option['option_id']]
                    );
                    continue;
                }

                if ($beforeById[$optionId]['activity'] !== $option['activity']) {
                    QueryUtils::sqlStatementThrowException(
                        'UPDATE `list_options` SET `activity` = ? WHERE `list_id` = ? AND `option_id` = ?',
                        [$beforeById[$optionId]['activity'], $listId, $option['option_id']]
                    );
                }
            }
        }
    }

    private function rowsLeft(): int
    {
        return $this->databaseInteger(QueryUtils::fetchSingleValue(
            'SELECT (SELECT COUNT(*) FROM `patient_data` WHERE `pid` = ?)'
            . ' + (SELECT COUNT(*) FROM `prescriptions` WHERE `patient_id` = ?)'
            . ' + (SELECT COUNT(*) FROM `lists` WHERE `pid` = ?) AS `row_count`',
            'row_count',
            [self::PID, self::PID, self::PID]
        ));
    }

    private function databaseInteger(mixed $value): int
    {
        $integerValue = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($integerValue)) {
            throw new UnexpectedValueException('The database query returned a non-integer value');
        }

        return $integerValue;
    }
}
