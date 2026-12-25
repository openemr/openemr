<?php

/**
 * Measures that count visits, such as CMS68, in MeasureCalculator. Each visit
 * is in or out of a population on its own, so an exception or exclusion for one
 * visit must not depend on the patient's other visits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cqm\Engine;

use OpenEMR\Cqm\Cql\Engine\MeasureCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpisodeOfCareTest extends TestCase
{
    private const LIBRARY = 'EpisodeTest';
    private const PATIENT_ID = '000000000000000000000001';
    private const VISITS = [
        'type' => 'Retrieve',
        'dataType' => '{urn:healthit-gov:qdm:v5_6}PositiveEncounterPerformed',
        'templateId' => 'PositiveEncounterPerformed',
    ];

    /**
     * @param array<string, list<string>> $populations population code => the ids of the visits in it
     * @param array<string, int> $expected
     */
    #[DataProvider('visitProvider')]
    public function testEachVisitIsCountedOnItsOwn(array $populations, array $expected): void
    {
        $result = self::calculate(self::measure($populations));

        $this->assertSame($expected, array_intersect_key($result, $expected));
    }

    /**
     * @return array<string, array{array<string, list<string>>, array<string, int>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function visitProvider(): array
    {
        return [
            'an exception stands beside another visit in the numerator' => [
                ['IPP' => ['a', 'b'], 'DENOM' => ['a', 'b'], 'NUMER' => ['a'], 'DENEXCEP' => ['b']],
                ['IPP' => 2, 'DENOM' => 2, 'NUMER' => 1, 'DENEXCEP' => 1],
            ],
            'an exception is dropped for a visit in the numerator' => [
                ['IPP' => ['a', 'b'], 'DENOM' => ['a', 'b'], 'NUMER' => ['a'], 'DENEXCEP' => ['a']],
                ['IPP' => 2, 'DENOM' => 2, 'NUMER' => 1, 'DENEXCEP' => 0],
            ],
            'an excluded visit leaves the numerator and the others stay' => [
                ['IPP' => ['a', 'b'], 'DENOM' => ['a', 'b'], 'DENEX' => ['a'], 'NUMER' => ['a', 'b']],
                ['IPP' => 2, 'DENOM' => 2, 'DENEX' => 1, 'NUMER' => 1],
            ],
            'a visit outside the initial population counts nowhere' => [
                ['IPP' => ['a'], 'DENOM' => ['a', 'b'], 'NUMER' => ['b']],
                ['IPP' => 1, 'DENOM' => 1, 'NUMER' => 0],
            ],
            'no visit qualifies' => [
                ['IPP' => [], 'DENOM' => ['a'], 'NUMER' => ['a']],
                ['IPP' => 0, 'DENOM' => 0, 'NUMER' => 0],
            ],
        ];
    }

    public function testAPopulationIsRelevantWhenItIsForAnyVisit(): void
    {
        $result = self::calculate(self::measure([
            'IPP' => ['a', 'b'], 'DENOM' => ['a', 'b'], 'NUMER' => ['a'], 'DENEXCEP' => ['b'],
        ]));

        $this->assertSame(
            ['IPP' => true, 'DENOM' => true, 'NUMER' => true, 'DENEXCEP' => true],
            $result['population_relevance']
        );
    }

    public function testAStratumCountsOnlyItsOwnVisits(): void
    {
        $measure = self::measure(['IPP' => ['a', 'b'], 'DENOM' => ['a', 'b'], 'NUMER' => ['a', 'b']], ['b']);

        $result = self::calculate($measure, 'Stratum_1');

        $this->assertSame(1, $result['STRAT']);
        $this->assertSame(1, $result['DENOM']);
        $this->assertSame(1, $result['NUMER']);
    }

    public function testObservationsOfVisitsAreRefusedAndNotDropped(): void
    {
        $measure = self::measure(['IPP' => ['a'], 'MSRPOPL' => ['a']], [], ['Visit Count']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Observations of episodes are not supported');

        self::calculate($measure);
    }

    /**
     * @param array<mixed> $measure
     * @return array<string, mixed>
     */
    private static function calculate(array $measure, string $populationSet = 'PopulationSet_1'): array
    {
        $visits = array_map(static fn (string $id): array => [
            '_type' => 'QDM::EncounterPerformed',
            'id' => $id,
            'qdmVersion' => '5.6',
            'dataElementCodes' => [['code' => '99213', 'system' => '2.16.840.1.113883.6.12']],
        ], ['a', 'b']);
        $patient = [
            '_id' => self::PATIENT_ID,
            '_type' => 'QDM::Patient',
            'qdmVersion' => '5.6',
            'birthDatetime' => '1960-01-01T00:00:00.000+00:00',
            'dataElements' => $visits,
        ];
        $results = (new MeasureCalculator($measure, []))->calculate([$patient], '202501010000');
        $result = $results[self::PATIENT_ID][$populationSet] ?? null;
        self::assertIsArray($result);
        return $result;
    }

    /**
     * A measure whose populations are lists of the visits with the given ids.
     * It says PATIENT, as the published bundles do for every measure.
     *
     * @param array<string, list<string>> $populations population code => visit ids
     * @param list<string> $stratum the visit ids of the one stratification, if any
     * @param list<string> $observationFunctions
     * @return array<mixed>
     */
    private static function measure(array $populations, array $stratum = [], array $observationFunctions = []): array
    {
        $define = static fn (string $name, array $expression): array => [
            'name' => $name, 'context' => 'Patient', 'accessLevel' => 'Public', 'expression' => $expression,
        ];
        $statement = static fn (string $name): array => ['library_name' => self::LIBRARY, 'statement_name' => $name];

        $defs = [$define('Stratum', self::visitsWithId($stratum))];
        $references = [];
        foreach ($populations as $code => $ids) {
            $defs[] = $define($code, self::visitsWithId($ids));
            $references[$code] = $statement($code);
        }
        foreach ($observationFunctions as $name) {
            $defs[] = $define($name, ['type' => 'Count', 'source' => self::VISITS]) + ['type' => 'FunctionDef', 'operand' => []];
        }
        return [
            '_id' => 'episode-test',
            'measure_scoring' => 'PROPORTION',
            'calculation_method' => 'PATIENT',
            'main_cql_library' => self::LIBRARY,
            'cql_libraries' => [[
                'library_name' => self::LIBRARY,
                'library_version' => '1.0.000',
                'is_main_library' => true,
                'statement_dependencies' => [],
                'elm' => ['library' => [
                    'identifier' => ['id' => self::LIBRARY, 'version' => '1.0.000'],
                    'usings' => ['def' => [['localIdentifier' => 'QDM', 'uri' => 'urn:healthit-gov:qdm:v5_6', 'version' => '5.6']]],
                    'statements' => ['def' => $defs],
                ]],
            ]],
            'population_sets' => [[
                'population_set_id' => 'PopulationSet_1',
                'populations' => $references,
                'observations' => array_map(static fn (string $name): array => [
                    'observation_function' => $statement($name),
                    'observation_parameter' => $statement('MSRPOPL'),
                ], $observationFunctions),
                'stratifications' => $stratum === [] ? [] : [[
                    'stratification_id' => 'Stratum_1',
                    'statement' => $statement('Stratum'),
                ]],
            ]],
        ];
    }

    /**
     * The CQL expression for the visits with the given ids.
     *
     * @param list<string> $ids
     * @return array<mixed>
     */
    private static function visitsWithId(array $ids): array
    {
        $literals = array_map(static fn (string $id): array => [
            'type' => 'Literal', 'valueType' => '{urn:hl7-org:elm-types:r1}String', 'value' => $id,
        ], $ids);
        return [
            'type' => 'Query',
            'source' => [['alias' => 'Visit', 'expression' => self::VISITS]],
            'relationship' => [],
            'where' => ['type' => 'In', 'operand' => [
                ['type' => 'Property', 'path' => 'id', 'scope' => 'Visit'],
                ['type' => 'List', 'element' => $literals],
            ]],
        ];
    }
}
