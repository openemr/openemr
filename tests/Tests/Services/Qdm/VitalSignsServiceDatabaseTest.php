<?php

/**
 * Vitals from the Vitals form, read from the database as the eCQMs read them: only the
 * requested patients, not from deleted forms, and each QRDA-imported exam counted once.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Qdm;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\Qdm\QdmRequestOne;
use OpenEMR\Services\Qdm\QdmRequestSome;
use OpenEMR\Services\Qdm\Services\PhysicalExamService;
use OpenEMR\Services\Qdm\Services\VitalSignsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VitalSignsServiceDatabaseTest extends TestCase
{
    // Synthetic patients; no patient_data rows are needed, and every row made here is removed.
    private const PID = 990611;
    private const OTHER_PID = 990612;

    protected function setUp(): void
    {
        $this->assertSame(0, $this->rowsLeft(), 'no rows for the synthetic patients before the test');
    }

    protected function tearDown(): void
    {
        $pids = [self::PID, self::OTHER_PID];
        QueryUtils::sqlStatementThrowException('DELETE FROM `forms` WHERE `pid` IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE d FROM `form_vital_details` AS d JOIN `form_vitals` AS v ON v.`id` = d.`form_id` WHERE v.`pid` IN (?, ?)', $pids);
        QueryUtils::sqlStatementThrowException("DELETE FROM `form_vitals` WHERE `pid` IN (?, ?)", $pids);
        QueryUtils::sqlStatementThrowException("DELETE FROM `form_observation` WHERE `pid` IN (?, ?)", $pids);
        $this->assertSame(0, $this->rowsLeft(), 'the synthetic rows are removed');
    }

    public function testOnlyTheRequestedPatientsVitalsAreRead(): void
    {
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128', 'bpd' => '82']);
        $this->vitals(self::OTHER_PID, '2026-03-02 09:00:00', ['bps' => '150', 'bpd' => '95']);

        $rows = $this->read(new QdmRequestOne((string)self::PID));
        $this->assertSame([[self::PID, 'LOINC:8462-4', 82.0], [self::PID, 'LOINC:8480-6', 128.0]], $rows);
        $both = $this->read(new QdmRequestSome([self::PID, self::OTHER_PID]));
        $this->assertCount(4, $both);
    }

    public function testABloodPressureTypedWithSpacesIsStillANumber(): void
    {
        // The Vitals form keeps blood pressure as typed. PHP's is_numeric() takes "128 ", so the form
        // accepts it, and it is still a reading; "128abc" is not.
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128 ', 'bpd' => ' 82']);
        $this->vitals(self::PID, '2026-03-09 09:00:00', ['bps' => '128abc', 'bpd' => '80']);

        $this->assertSame(
            [[self::PID, 'LOINC:8462-4', 80.0], [self::PID, 'LOINC:8462-4', 82.0], [self::PID, 'LOINC:8480-6', 128.0]],
            $this->read(new QdmRequestOne((string)self::PID))
        );
        $values = $this->values(new QdmRequestOne((string)self::PID));
        $this->assertSame(['80', '82', '128'], $values, 'read without the spaces');
    }

    /** @return iterable<string, array{string}> */
    public static function notABloodPressure(): iterable
    {
        // Each is a number to PHP's is_numeric() or to MySQL, but not digits with an optional
        // decimal part. Blank stands for empty too: TRIM makes them the same value.
        yield 'a sign' => ['+128'];
        yield 'an exponent' => ['1e2'];
        yield 'a trailing decimal point' => ['128.'];
        yield 'blank' => ['   '];
    }

    #[DataProvider('notABloodPressure')]
    public function testOnlyDigitsWithAnOptionalDecimalPartAreRead(string $bps): void
    {
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => $bps]);

        $this->assertSame([], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAnImportedExamWithSpacesStillMatchesItsVitalsCopy(): void
    {
        // PhysicalExamService reads an exam of "128 " as 128, so its Vitals copy is the same reading
        // and is left to it, as for "128".
        $this->observation(self::PID, '2026-03-02 09:00:00', '8480-6', '128 ', 'mm[Hg]');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128']);

        $this->assertSame([], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAVitalsFormThatWasDeletedIsNotRead(): void
    {
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128'], deleted: true);
        $this->vitals(self::PID, '2026-03-09 09:00:00', ['bps' => '131']);

        $this->assertSame([[self::PID, 'LOINC:8480-6', 131.0]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAReadingCountsOnceWhileAVitalsFormFilingItIsKept(): void
    {
        // A C-CDA import of the same document again files the same reading in another Vitals form: it is
        // read once, and still read when one of the two forms is deleted from the visit.
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128'], forms: 2);
        $this->vitals(self::PID, '2026-03-09 09:00:00', ['bps' => '131'], deletedCopies: 1);
        // A reading no Vitals form files is what the patient delete leaves behind: not read.
        $this->vitals(self::PID, '2026-03-16 09:00:00', ['bps' => '135'], forms: 0);
        // Control: another patient's deleted Vitals form with this reading's id hides nothing.
        $this->vitals(self::PID, '2026-03-23 09:00:00', ['bps' => '138'], otherPatientsDeletedForm: true);

        $this->assertSame(
            [[self::PID, 'LOINC:8480-6', 128.0], [self::PID, 'LOINC:8480-6', 131.0], [self::PID, 'LOINC:8480-6', 138.0]],
            $this->read(new QdmRequestOne((string)self::PID)),
        );
    }

    public function testADifferentReadingTheSameDayIsKept(): void
    {
        // CMS165 takes the lowest blood pressure of the most recent day: a second reading must not be lost.
        $this->observation(self::PID, '2026-03-02 08:15:00', '8480-6', '150', 'mm[Hg]');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128']);

        $this->assertSame([[self::PID, 'LOINC:8480-6', 128.0]], $this->read(new QdmRequestOne((string)self::PID)));
        $exams = $this->service(PhysicalExamService::class, new QdmRequestOne((string)self::PID))->executeQuery();
        $this->assertInstanceOf(\ADORecordSet::class, $exams);
        $values = [];
        while (is_array($row = QueryUtils::fetchArrayFromResultSet($exams))) {
            $values[] = self::text($row['ob_value']);
        }
        $this->assertSame(['150'], $values, "and the earlier reading is still the exam service's");
    }

    public function testAQrdaImportedExamIsCountedOnce(): void
    {
        // The import writes each exam to form_observation and to a Vitals form; the date can differ in form,
        // and weight arrives as 3141-9 or 29463-7.
        $this->observation(self::PID, '2026-03-02 09:00:00', '8480-6', '128', 'mm[Hg]');
        $this->observation(self::PID, '2026-03-02 00:00:00', '3141-9', '70.3', 'kg');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128', 'weight' => '70.30', 'BMI' => '18.7']);

        $this->assertSame(
            [[self::PID, 'LOINC:39156-5', 18.7]],
            $this->read(new QdmRequestOne((string)self::PID)),
            "blood pressure and weight are the imported exams' copies; the BMI is only in the Vitals form"
        );
    }

    public function testAnExamInMetricUnitsMatchesItsConvertedVitalsCopy(): void
    {
        // The import stores 70.3 kg as 154.98497 lb and 172.5 cm as 67.913386 in in the Vitals form. Copies
        // imported before it converted (70.30 for 70.3 kg) still match, in testAQrdaImportedExamIsCountedOnce.
        $this->observation(self::PID, '2026-03-02 00:00:00', '29463-7', '70.3', 'kg');
        $this->observation(self::PID, '2026-03-02 00:00:00', '8302-2', '172.5', 'cm');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['weight' => '154.98497', 'height' => '67.913386']);

        $this->assertSame([], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAnExamInMetricUnitsDoesNotHideADifferentReading(): void
    {
        // 68 kg is 149.914338 lb: a Vitals form reading of 160 lb the same day is another weighing.
        $this->observation(self::PID, '2026-03-02 00:00:00', '29463-7', '68', 'kg');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['weight' => '160']);

        $this->assertSame([[self::PID, 'LOINC:29463-7', 160.0]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testADeletedExamDoesNotHideItsVitalsCopy(): void
    {
        // The measures leave a deleted exam out, so its Vitals copy is the reading left: deleted in
        // the Observation form (activity 0), or with its Observation form deleted from the visit.
        $this->observation(self::PID, '2026-03-02 09:00:00', '8480-6', '128', 'mm[Hg]', activity: 0);
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128']);
        $this->observation(self::PID, '2026-03-09 09:00:00', '8480-6', '131', 'mm[Hg]', formDeleted: true);
        $this->vitals(self::PID, '2026-03-09 09:00:00', ['bps' => '131']);
        // An exam in an Observation form that is kept still hides its copy.
        $this->observation(self::PID, '2026-03-16 09:00:00', '8480-6', '133', 'mm[Hg]', formDeleted: false);
        $this->vitals(self::PID, '2026-03-16 09:00:00', ['bps' => '133']);

        $this->assertSame([[self::PID, 'LOINC:8480-6', 128.0], [self::PID, 'LOINC:8480-6', 131.0]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testReadingsAreComparedAtTheirStoredPrecision(): void
    {
        // form_vitals keeps BMI, height and weight to six places: two BMIs either side of 25 that round
        // to the same hundredth are two readings, while an imported copy of the same value still matches.
        $this->observation(self::PID, '2026-03-02 08:15:00', '39156-5', '25.004', 'kg/m2');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['BMI' => '24.996']);
        $this->observation(self::PID, '2026-03-03 09:00:00', '3141-9', '70.123456', 'kg');
        $this->vitals(self::PID, '2026-03-03 09:00:00', ['weight' => '70.123456']);

        $this->assertSame([[self::PID, 'LOINC:39156-5', 24.996]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAnExamWhoseValueIsNotANumberDoesNotHideAReading(): void
    {
        // PhysicalExamService reads "128abc" as no result; CAST alone would read it as 128 and drop the reading.
        $this->observation(self::PID, '2026-03-02 09:00:00', '8480-6', '128abc', 'mm[Hg]');
        $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128']);

        $this->assertSame([[self::PID, 'LOINC:8480-6', 128.0]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAVitalRecordedAsNotDoneIsReadWithItsReason(): void
    {
        $id = $this->vitals(self::PID, '2026-03-02 09:00:00', ['weight' => '160']);
        $this->reason($id, 'BMI', 'SNOMED-CT:183945002');
        $this->reason($id, 'bps', 'SNOMED-CT:183932001');

        $this->assertSame(
            [['LOINC:39156-5', 'SNOMED-CT:183945002'], ['LOINC:8480-6', 'SNOMED-CT:183932001']],
            $this->notDone(),
        );
    }

    /**
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notANotDoneVital(): array
    {
        return [
            'the vital was taken' => ['bps', '128', 'SNOMED-CT:183945002', 'negated'],
            'a reason for something still to be done' => ['bps', '', 'SNOMED-CT:183945002', 'pending'],
            'no reason code' => ['bps', '', '', 'negated'],
            'a reason code with no code system' => ['bps', '', '183945002', 'negated'],
            'a reason code of 0, which makeQdmCode() reads as no code' => ['bps', '', 'SNOMED-CT:0', 'negated'],
            'a vital no measure reads' => ['pulse', '', 'SNOMED-CT:183945002', 'negated'],
        ];
    }

    #[DataProvider('notANotDoneVital')]
    public function testOnlyAVitalNotTakenForAReasonIsNotDone(string $column, string $value, string $reasonCode, string $status): void
    {
        $id = $this->vitals(self::PID, '2026-03-02 09:00:00', [$column => $value]);
        $this->reason($id, $column, $reasonCode, $status);

        $this->assertSame([], $this->notDone());
    }

    public function testAReadingWithANegatedReasonIsStillRead(): void
    {
        $id = $this->vitals(self::PID, '2026-03-02 09:00:00', ['bps' => '128']);
        $this->reason($id, 'bps', 'SNOMED-CT:183945002');

        $this->assertSame([[self::PID, 'LOINC:8480-6', 128.0]], $this->read(new QdmRequestOne((string)self::PID)));
    }

    public function testAVitalNotDoneInADeletedVitalsFormIsNotRead(): void
    {
        $id = $this->vitals(self::PID, '2026-03-02 09:00:00', ['weight' => '160'], deleted: true);
        $this->reason($id, 'BMI', 'SNOMED-CT:183945002');

        $this->assertSame([], $this->notDone());
    }

    public function testAnImportedExamNotDoneIsCountedOnce(): void
    {
        // The import writes an exam not done to form_observation and to a Vitals form, as it does one that was.
        $this->observation(self::PID, '2026-03-02 09:00:00', '39156-5', '', '');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_observation` SET `ob_reason_status` = ?, `ob_reason_code` = ? WHERE `pid` = ?',
            ['negated', 'SNOMED-CT:183945002', self::PID],
        );
        $id = $this->vitals(self::PID, '2026-03-02 00:00:00', ['weight' => '160']);
        $this->reason($id, 'BMI', 'SNOMED-CT:183945002');
        $this->reason($id, 'bps', 'SNOMED-CT:183945002');

        $this->assertSame([['LOINC:8480-6', 'SNOMED-CT:183945002']], $this->notDone(), 'the blood pressure is only in the Vitals form');
    }

    public function testADeletedExamNotDoneDoesNotHideItsVitalsCopy(): void
    {
        // The same rule as for a reading, in testADeletedExamDoesNotHideItsVitalsCopy.
        $this->observation(self::PID, '2026-03-02 09:00:00', '39156-5', '', '', activity: 0);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_observation` SET `ob_reason_status` = ?, `ob_reason_code` = ? WHERE `pid` = ?',
            ['negated', 'SNOMED-CT:183945002', self::PID],
        );
        $id = $this->vitals(self::PID, '2026-03-02 00:00:00', ['weight' => '160']);
        $this->reason($id, 'BMI', 'SNOMED-CT:183945002');

        $this->assertSame([['LOINC:39156-5', 'SNOMED-CT:183945002']], $this->notDone());
    }

    /** A reason recorded for one vital of a Vitals form. */
    private function reason(int $vitalsId, string $column, string $code, string $status = 'negated'): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `form_vital_details` (`form_id`, `vitals_column`, `reason_code`, `reason_status`) VALUES (?, ?, ?, ?)',
            [$vitalsId, $column, $code, $status],
        );
    }

    /** @return list<array{string, string}> code and reason of each vital read as not done, sorted */
    private function notDone(): array
    {
        $result = $this->service(VitalSignsService::class, new QdmRequestOne((string)self::PID))->executeQuery();
        $this->assertInstanceOf(\ADORecordSet::class, $result);
        $rows = [];
        while (is_array($row = QueryUtils::fetchArrayFromResultSet($result))) {
            if (($row['reason_code'] ?? null) !== null) {
                $this->assertNull($row['value']);
                $rows[] = [self::text($row['code']), self::text($row['reason_code'])];
            }
        }
        sort($rows);
        return $rows;
    }

    /** @return list<array{int, string, float}> pid, code and value of each vital read, sorted: the query's UNION ALL has no order */
    private function read(QdmRequestOne|QdmRequestSome $request): array
    {
        $result = $this->service(VitalSignsService::class, $request)->executeQuery();
        $this->assertInstanceOf(\ADORecordSet::class, $result);
        $rows = [];
        while (is_array($row = QueryUtils::fetchArrayFromResultSet($result))) {
            $rows[] = [(int)self::number($row['pid']), self::text($row['code']), (float)self::number($row['value'])];
        }
        sort($rows);
        return $rows;
    }

    /**
     * @template T of VitalSignsService|PhysicalExamService
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class, QdmRequestOne|QdmRequestSome $request): VitalSignsService|PhysicalExamService
    {
        return new $class($request, new CodeTypesService());
    }

    /**
     * A Vitals form's reading, filed in $forms forms rows (kept, or with $deleted all deleted from the
     * visit), plus $deletedCopies deleted ones, plus another patient's deleted one if asked.
     *
     * @param array<string, string> $values form_vitals column => value
     * @return int the form_vitals id
     */
    private function vitals(int $pid, string $date, array $values, bool $deleted = false, int $forms = 1, int $deletedCopies = 0, bool $otherPatientsDeletedForm = false): int
    {
        $columns = array_keys($values);
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `form_vitals` (`pid`, `date`, `activity`, ' . implode(', ', array_map(static fn(string $c): string => "`$c`", $columns)) . ') VALUES (?, ?, 1'
            . str_repeat(', ?', count($columns)) . ')',
            array_merge([$pid, $date], array_values($values)),
        );
        $filings = array_merge(array_fill(0, $forms, [$pid, $deleted]), array_fill(0, $deletedCopies, [$pid, true]));
        if ($otherPatientsDeletedForm) {
            $filings[] = [self::OTHER_PID, true];
        }
        foreach ($filings as [$formPid, $formDeleted]) {
            QueryUtils::sqlInsert(
                "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`, `deleted`, `formdir`)"
                . " VALUES (?, 0, 'Vitals', ?, ?, 'test', 'Default', 1, ?, 'vitals')",
                [$date, $id, $formPid, $formDeleted ? 1 : 0],
            );
        }
        return $id;
    }

    /**
     * An exam with no form (form_id 0, as the QRDA import writes them), or, with $formDeleted, in an
     * Observation form of its own that is kept (false) or deleted from the visit (true).
     */
    private function observation(int $pid, string $date, string $loinc, string $value, string $unit, int $activity = 1, ?bool $formDeleted = null): void
    {
        $formId = 0;
        if ($formDeleted !== null) {
            $formId = (int)self::number(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(`form_id`), 0) + 1 AS id FROM `form_observation`', 'id'));
            QueryUtils::sqlInsert(
                "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`, `deleted`, `formdir`)"
                . " VALUES (?, 0, 'Observation', ?, ?, 'test', 'Default', 1, ?, 'observation')",
                [$date, $formId, $pid, $formDeleted ? 1 : 0],
            );
        }
        QueryUtils::sqlInsert(
            "INSERT INTO `form_observation` (`form_id`, `date`, `pid`, `encounter`, `user`, `groupname`, `authorized`, `activity`,"
            . " `code`, `observation`, `ob_value`, `ob_unit`, `ob_type`) VALUES (?, ?, ?, 0, 'test', 'Default', 1, ?, ?, 'test exam', ?, ?, ?)",
            [$formId, $date, $pid, $activity, "LOINC:$loinc", $value, $unit, PhysicalExamService::OB_TYPE_PHYSICAL_EXAM],
        );
    }

    private function rowsLeft(): int
    {
        $pids = [self::PID, self::OTHER_PID];
        return (int)self::number(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `forms` WHERE `pid` IN (?, ?)', 'n', $pids))
            + (int)self::number(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `form_vitals` WHERE `pid` IN (?, ?)', 'n', $pids))
            + (int)self::number(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `form_observation` WHERE `pid` IN (?, ?)', 'n', $pids));
    }

    private static function number(mixed $value): int|float|string
    {
        self::assertIsNumeric($value);
        return $value;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);
        return $value;
    }

    /** @return list<string> the value of each vital read, as the query returns it, sorted */
    private function values(QdmRequestOne $request): array
    {
        $result = $this->service(VitalSignsService::class, $request)->executeQuery();
        $this->assertInstanceOf(\ADORecordSet::class, $result);
        $values = [];
        while (is_array($row = QueryUtils::fetchArrayFromResultSet($result))) {
            $values[] = self::text($row['value']);
        }
        sort($values);
        return $values;
    }
}
