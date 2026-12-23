<?php

/**
 * Patient values that cqm-models rejects or converts. One value its type
 * rejects, such as a lab result in mmHg, must leave that attribute unset and
 * not stop the measure from calculating. The expected values are what
 * cqm-models 4 and Node's Date give for the same input. CQL Time values are
 * the exception: cqm-models reads them, and this engine leaves them unset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cqm\Cql\Qdm;

use OpenEMR\Cqm\Cql\Qdm\JsDate;
use OpenEMR\Cqm\Cql\Qdm\QdmPatient;
use OpenEMR\Cqm\Cql\Types\CqlDateTime;
use OpenEMR\Cqm\Cql\Types\Quantity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QdmPatientCastTest extends TestCase
{
    #[DataProvider('rejectedResultProvider')]
    public function testARejectedResultLeavesTheAttributeUnsetAndKeepsThePatient(mixed $result): void
    {
        $patient = new QdmPatient([
            '_id' => 'patient-1',
            'dataElements' => [
                ['_type' => 'QDM::LaboratoryTestPerformed', 'result' => $result],
                ['_type' => 'QDM::LaboratoryTestPerformed', 'result' => ['value' => 7, 'unit' => '%']],
            ],
        ]);

        $this->assertCount(2, $patient->dataElements);
        $this->assertArrayNotHasKey('result', $patient->dataElements[0]->fields);
        $kept = $patient->dataElements[1]->fields['result'] ?? null;
        $this->assertInstanceOf(Quantity::class, $kept);
        $this->assertSame('%', $kept->unit);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedResultProvider(): array
    {
        return [
            'unit that is not UCUM' => [['value' => 120, 'unit' => 'mmHg']],
            'reference lab unit' => [['value' => 250, 'unit' => 'THOUS/MCL']],
            'no value' => [['value' => null, 'unit' => 'mg']],
            'value that is not a number' => [['value' => 'pending', 'unit' => 'mg']],
            'time of day' => ['12:30'],
        ];
    }

    #[DataProvider('rankProvider')]
    public function testANumberFieldIsCastToANumber(mixed $rank, int|float|null $expected): void
    {
        $diagnosis = QdmPatient::castObject('DiagnosisComponent', ['rank' => $rank], true);

        $this->assertArrayHasKey('rank', $diagnosis->fields);
        $this->assertSame($expected, $diagnosis->fields['rank']);
    }

    /**
     * @return array<string, array{mixed, int|float|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rankProvider(): array
    {
        return [
            'numeric string' => ['1', 1.0],
            'integer' => [1, 1],
            'true' => [true, 1],
            'empty string' => ['', null],
            'null' => [null, null],
        ];
    }

    public function testANumberFieldThatIsNotNumericIsLeftUnset(): void
    {
        $diagnosis = QdmPatient::castObject('DiagnosisComponent', ['rank' => 'first'], true);

        $this->assertArrayNotHasKey('rank', $diagnosis->fields);
    }

    #[DataProvider('descriptionProvider')]
    public function testAStringFieldIsCastToAString(mixed $description, ?string $expected): void
    {
        $element = QdmPatient::castObject('LaboratoryTestPerformed', ['description' => $description]);

        $this->assertArrayHasKey('description', $element->fields);
        $this->assertSame($expected, $element->fields['description']);
    }

    /**
     * @return array<string, array{mixed, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function descriptionProvider(): array
    {
        return [
            'integer' => [5, '5'],
            'decimal' => [1.5, '1.5'],
            'boolean' => [true, 'true'],
            'null' => [null, null],
            'string' => ['A1c', 'A1c'],
        ];
    }

    #[DataProvider('dateProvider')]
    public function testDatesAreReadAsNodeReadsThem(string $value, ?string $expected): void
    {
        $dateTime = CqlDateTime::fromQdmString($value);

        $this->assertSame($expected, $dateTime?->toString());
        $this->assertSame($expected !== null, JsDate::parses($value));
        $element = QdmPatient::castObject('LaboratoryTestPerformed', ['relevantDatetime' => $value]);
        $this->assertSame($expected !== null, isset($element->fields['relevantDatetime']));
    }

    /**
     * @return array<string, array{string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dateProvider(): array
    {
        return [
            'offset with a colon' => ['2025-03-01T08:00:00+05:30', '2025-03-01T02:30:00.000+00:00'],
            'offset without a colon' => ['2025-03-01T08:00:00+0530', '2025-03-01T02:30:00.000+00:00'],
            'year only' => ['2025', '2025-01-01T00:00:00.000+00:00'],
            'year and month' => ['2025-03', '2025-03-01T00:00:00.000+00:00'],
            'day past a short month' => ['2025-02-30', '2025-03-02T00:00:00.000+00:00'],
            'midnight as 24:00' => ['2025-03-01T24:00:00Z', '2025-03-02T00:00:00.000+00:00'],
            'time after 24:00' => ['2025-03-01T24:01:00Z', null],
            'hour out of range' => ['2025-03-01T25:00:00Z', null],
            'minute out of range' => ['2025-03-01T10:60:00Z', null],
            'second out of range' => ['2025-03-01T10:10:60Z', null],
            'offset hour out of range' => ['2025-03-01T08:00:00+25:00', null],
            'month out of range' => ['2025-13-01T00:00:00Z', null],
            'day out of range' => ['2025-02-32', null],
            'zero month' => ['2025-00-15', null],
            'zero day' => ['2025-05-00', null],
            'MySQL zero date' => ['0000-00-00T00:00:00+00:00', null],
            'year only with a time' => ['2025T12:00Z', '2025-01-01T12:00:00.000+00:00'],
            'six-digit year' => ['+002025-03-01T00:00:00Z', '2025-03-01T00:00:00.000+00:00'],
            'six-digit year of minus zero' => ['-000000-01-01T00:00:00Z', null],
            'last date JavaScript has' => ['+275760-09-13T00:00:00Z', '275760-09-13T00:00:00.000+00:00'],
            'past the last date JavaScript has' => ['+275760-09-13T00:00:00.001Z', null],
            'before the first date JavaScript has' => ['-271821-04-19T23:59:59Z', null],
            'signed four-digit year' => ['+2025-03-01T00:00:00Z', null],
            '24:00 with an offset' => ['2025-03-01T24:00+0530', '2025-03-01T18:30:00.000+00:00'],
            '24:00 with an offset out of range' => ['2025-03-01T24:00+0060', null],
        ];
    }
}
