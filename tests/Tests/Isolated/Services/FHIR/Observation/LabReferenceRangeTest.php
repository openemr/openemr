<?php

/**
 * What each shape of laboratory reference range becomes in a FHIR Observation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR\Observation;

use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\FHIR\Observation\FhirObservationLaboratoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabReferenceRangeTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, float|string>}> stored range, expected bounds and text
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ranges(): array
    {
        return [
            'two bounds' => ['3.5-5.1', ['low' => 3.5, 'high' => 5.1]],
            'two bounds with spaces' => [' 3.5 - 5.1 ', ['low' => 3.5, 'high' => 5.1]],
            'two bounds with an en dash' => ['3.5–5.1', ['low' => 3.5, 'high' => 5.1]],
            'a low of zero' => ['0-100', ['low' => 0.0, 'high' => 100.0]],
            'a negative low' => ['-2.0-2.0', ['low' => -2.0, 'high' => 2.0]],
            'two negative bounds' => ['-5--1', ['low' => -5.0, 'high' => -1.0]],
            'two bounds with exponents' => ['1e2-2E+2', ['low' => 100.0, 'high' => 200.0]],
            'a negative exponent' => ['1e-2-1e2', ['low' => 0.01, 'high' => 100.0]],
            'a decimal point with nothing after it' => ['1.-2.', ['low' => 1.0, 'high' => 2.0]],
            'non-breaking spaces' => ["\u{A0}1\u{A0}-\u{A0}2\u{A0}", ['low' => 1.0, 'high' => 2.0]],
            'a bound too large for a float' => ['1-1e999', ['text' => '1-1e999']],
            'at least, too large for a float' => ['>=1e999', ['text' => '>=1e999']],
            'at least' => ['>=60', ['low' => 60.0]],
            'at most' => ['<= 200', ['high' => 200.0]],
            // FHIR's bounds are inclusive, so 60 itself would wrongly count as in range.
            'above' => ['>60', ['text' => '>60']],
            'below' => ['<200', ['text' => '<200']],
            'words' => ['Negative', ['text' => 'Negative']],
            'bounds with a unit' => ['3.5-5.1 mmol/L', ['text' => '3.5-5.1 mmol/L']],
            'more than two numbers' => ['3-5-7', ['text' => '3-5-7']],
            // PHP reads digits of other scripts as 0, so they stay as text.
            'two bounds in Arabic digits' => ['٣-٥', ['text' => '٣-٥']],
            'at least, in Arabic digits' => ['>=٦٠', ['text' => '>=٦٠']],
            'bounds the wrong way round' => ['5.1-3.5', ['text' => '5.1-3.5']],
        ];
    }

    /**
     * The bounds and text sent are exactly the expected ones, and a bound not known is left out.
     *
     * @param array<string, float|string> $expected
     */
    #[DataProvider('ranges')]
    public function testARangeIsSentAsTheLaboratoryGaveIt(string $stored, array $expected): void
    {
        $ranges = $this->observation($stored)['referenceRange'] ?? null;
        $this->assertIsArray($ranges);
        $this->assertCount(1, $ranges);
        $range = $ranges[0] ?? null;
        $this->assertIsArray($range);

        $sent = [];
        foreach ($range as $key => $part) {
            $sent[$key] = is_array($part) ? $part['value'] ?? null : $part;
        }
        $this->assertEquals($expected, $sent);
    }

    /** No range, or a number that names no bound, sends nothing. */
    #[DataProvider('noRanges')]
    public function testNothingIsSentWithoutARange(?string $stored): void
    {
        $this->assertArrayNotHasKey('referenceRange', $this->observation($stored));
    }

    /**
     * @return array<string, array{?string}> stored range
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noRanges(): array
    {
        return ['none' => [null], 'empty' => [''], 'spaces' => ['  '], 'a non-breaking space' => ["\u{A0}"], 'one number' => ['0.5']];
    }

    /**
     * The Observation as an app receives it.
     *
     * @return array<array-key, mixed>
     */
    private function observation(?string $range): array
    {
        $observation = (new FhirObservationLaboratoryService())->parseOpenEMRRecord([
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'range' => $range,
            'units' => 'mg/dL',
        ]);
        $decoded = Json::decode(Json::encode($observation));
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
