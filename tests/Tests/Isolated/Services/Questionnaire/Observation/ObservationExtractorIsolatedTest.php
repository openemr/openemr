<?php

/**
 * Isolated tests for turning QuestionnaireResponse answers into the observations their
 * Questionnaire's SDC flags ask for, and for where vital signs among them are stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Questionnaire\Observation;

use OpenEMR\Services\Questionnaire\Observation\ExtractedObservation;
use OpenEMR\Services\Questionnaire\Observation\ExtractedValueType;
use OpenEMR\Services\Questionnaire\Observation\ObservationExtractionRules;
use OpenEMR\Services\Questionnaire\Observation\ObservationExtractor;
use OpenEMR\Services\Questionnaire\Observation\VitalSignColumns;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ObservationExtractorIsolatedTest extends TestCase
{
    private const DATA = __DIR__ . '/../../../../data/Services/FHIR/QuestionnaireResponse/';

    public function testAQuestionnaireWithoutTheSdcFlagRecordsNothing(): void
    {
        $this->assertSame([], self::extract(self::phq9(), self::phq9Response()));
    }

    /**
     * form_observation stores at most 255 bytes of a linkId; a cut one would no longer match its
     * answers on the next recording, so such an item isn't recorded. 128 'é' are 256 bytes.
     */
    public function testAnItemWhoseLinkIdIsTooLongToStoreIsNotRecorded(): void
    {
        $long = str_repeat("\u{e9}", 128);
        $this->assertSame(ObservationExtractionRules::MAX_LINK_ID_BYTES + 1, strlen($long));
        $atLimit = str_repeat('a', ObservationExtractionRules::MAX_LINK_ID_BYTES);
        $questionnaire = self::withLinkIds(self::phq9(), [$long, $atLimit]);
        $questionnaire['extension'] = [self::flag(true)];
        $response = self::withLinkIds(self::phq9Response(), [$long, $atLimit]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->stringContains('linkId is longer than'), $this->callback(fn(array $context): bool => $context['bytes'] === 256));

        $observations = ObservationExtractor::extract($questionnaire, $response, $logger);
        $linkIds = array_map(fn(ExtractedObservation $o): string => $o->rule->linkId, $observations);

        $this->assertCount(10, $linkIds);
        $this->assertNotContains($long, $linkIds);
        $this->assertContains($atLimit, $linkIds);
    }

    public function testAFlaggedPhq9RecordsEachCodedAnswerAndTheTotal(): void
    {
        $questionnaire = self::phq9();
        $questionnaire['extension'] = [self::flag(true)];

        $observations = self::extract($questionnaire, self::phq9Response());

        $this->assertCount(11, $observations);
        $first = $observations[0];
        $this->assertSame('44250-9', $first->rule->code);
        $this->assertSame('http://loinc.org', $first->rule->codeSystem);
        $this->assertSame('survey', $first->rule->category);
        $this->assertSame(ExtractedValueType::Coding, $first->valueType);
        $this->assertSame(['LA6570-1', 'http://loinc.org', 'More than half the days'], [$first->value, $first->valueSystem, $first->valueDisplay]);
        $total = self::byCode($observations, '44261-6');
        $this->assertSame(ExtractedValueType::Quantity, $total->valueType);
        $this->assertSame('12', $total->value);
        $this->assertSame(0, $total->answerIndex);
    }

    public function testAnItemTurnsOffTheFlagItInheritsAndACalculatedTotalIsAScore(): void
    {
        $questionnaire = self::phq9();
        $questionnaire['extension'] = [self::flag(true)];
        $items = ObservationExtractionRules::list($questionnaire['item']);
        foreach ($items as $index => $item) {
            if ($item['linkId'] === '/69722-7') {
                $items[$index]['extension'] = [self::flag(false)];
            }
            if ($item['linkId'] === '/44261-6') {
                $items[$index]['extension'] = [[
                    'url' => ObservationExtractionRules::CALCULATED_URL,
                    'valueExpression' => ['language' => 'text/fhirpath', 'expression' => 'sum'],
                ]];
            }
        }
        $questionnaire['item'] = $items;

        $observations = self::extract($questionnaire, self::phq9Response());

        $this->assertCount(10, $observations);
        $this->assertNotContains('69722-7', array_map(fn(ExtractedObservation $o): string => $o->rule->code, $observations));
        $this->assertSame('{score}', self::byCode($observations, '44261-6')->unit);
    }

    public function testAGroupFlaggedItselfIsAPanelAndItsVitalSignsGoToVitalsColumns(): void
    {
        $observations = self::extract(self::homeVitals(), [
            'item' => [
                ['linkId' => 'bp', 'item' => [
                    ['linkId' => 'systolic', 'answer' => [['valueInteger' => 120]]],
                    ['linkId' => 'diastolic', 'answer' => [['valueInteger' => 80]]],
                ]],
                ['linkId' => 'weight', 'answer' => [['valueQuantity' => ['value' => 70, 'code' => 'kg']]]],
                ['linkId' => 'temperature', 'answer' => [['valueDecimal' => 37]]],
                ['linkId' => 'height', 'answer' => [['valueDecimal' => 180]]],
                ['linkId' => 'glucose', 'answer' => [['valueInteger' => 105]]],
            ],
        ]);

        $this->assertCount(5, $observations);
        $panel = $observations[0];
        $this->assertSame(ExtractedValueType::Panel, $panel->valueType);
        $this->assertSame('85354-9', $panel->rule->code);
        $this->assertSame(['8480-6', '8462-4'], array_map(fn(ExtractedObservation $o): string => $o->rule->code, $panel->members));
        $this->assertSame(['bps', '120'], VitalSignColumns::columnFor($panel->members[0]));
        $this->assertSame(['bpd', '80'], VitalSignColumns::columnFor($panel->members[1]));
        $this->assertSame(['weight', '154.323584'], VitalSignColumns::columnFor($observations[1]), 'kilograms in pounds');
        $this->assertSame(['temperature', '98.6'], VitalSignColumns::columnFor($observations[2]), 'Celsius in Fahrenheit');
        $this->assertSame(['height', '70.866142'], VitalSignColumns::columnFor($observations[3]), 'centimeters in inches');
        $this->assertNull(VitalSignColumns::columnFor($observations[4]), 'glucose has no vitals column');
        $this->assertSame('mg/dL', $observations[4]->unit);
    }

    public function testAVitalSignInAUnitThatCannotBeConvertedHasNoColumnButIsStillAVitalSign(): void
    {
        $observations = self::extract(self::homeVitals(), [
            'item' => [['linkId' => 'weight', 'answer' => [['valueQuantity' => ['value' => 11, 'code' => '[stone_av]']]]]],
        ]);

        $this->assertCount(1, $observations);
        $this->assertNull(VitalSignColumns::columnFor($observations[0]));
        $this->assertTrue(VitalSignColumns::isVitalSign($observations[0]->rule), 'so it is not recorded as an observation either');
    }

    public function testVitalSignCodesAreKnownByCodeWhateverTheCategory(): void
    {
        $questionnaire = self::homeVitals();
        $questionnaire['extension'] = [self::flag(true)];
        $observations = self::extract($questionnaire, [
            'item' => [
                ['linkId' => 'bp', 'item' => [['linkId' => 'systolic', 'answer' => [['valueInteger' => 120]]]]],
                ['linkId' => 'weight', 'answer' => [['valueQuantity' => ['value' => 70, 'code' => 'kg']]]],
                ['linkId' => 'glucose', 'answer' => [['valueInteger' => 105]]],
            ],
        ]);

        $this->assertSame('survey', $observations[1]->rule->category);
        $this->assertSame(['weight', '154.323584'], VitalSignColumns::columnFor($observations[1]), 'a weight in a survey still goes to Vitals');
        $this->assertTrue(VitalSignColumns::isVitalSign($observations[0]->rule), 'the blood pressure panel');
        $this->assertFalse(VitalSignColumns::isVitalSign($observations[2]->rule), 'glucose');
    }

    public function testAUsCoreCategoryIsRecordedAsASurveyThatCarriesIt(): void
    {
        $category = static fn(string $system, string $code): array => [
            'url' => ObservationExtractionRules::CATEGORY_URL,
            'valueCodeableConcept' => ['coding' => [['system' => $system, 'code' => $code]]],
        ];
        $questionnaire = self::phq9();
        $questionnaire['extension'] = [self::flag(true), $category('http://hl7.org/fhir/us/core/CodeSystem/us-core-category', 'sdoh')];
        $items = ObservationExtractionRules::list($questionnaire['item']);
        // An item asks for exam, an observation-category code, and another for a code in neither
        // system, which is ignored, so the Questionnaire's sdoh applies.
        $items[0]['extension'] = [$category('http://terminology.hl7.org/CodeSystem/observation-category', 'exam')];
        $items[1]['extension'] = [$category('http://example.org/local', 'local-thing')];
        // A local code that collides with an observation-category code is not one either.
        $items[2]['extension'] = [$category('http://example.org/local', 'exam')];
        $questionnaire['item'] = $items;

        $observations = self::extract($questionnaire, self::phq9Response());

        $this->assertSame(['exam', null], [$observations[0]->rule->category, $observations[0]->rule->usCoreCategory]);
        $this->assertSame(['survey', 'sdoh'], [$observations[1]->rule->category, $observations[1]->rule->usCoreCategory]);
        $this->assertSame(['survey', 'sdoh'], [$observations[2]->rule->category, $observations[2]->rule->usCoreCategory], 'a local exam is ignored');
        $this->assertSame(['survey', 'sdoh'], [$observations[3]->rule->category, $observations[3]->rule->usCoreCategory]);
    }

    public function testPressureRateAndSaturationGoToVitalsOnlyInTheirOwnUnits(): void
    {
        $item = static fn(string $linkId, string $code, ?string $unit): array => [
            'linkId' => $linkId,
            'type' => 'decimal',
            'code' => [self::loinc($code)],
            'extension' => $unit === null ? [] : [['url' => ObservationExtractionRules::UNIT_URL, 'valueCoding' => ['code' => $unit]]],
        ];
        $questionnaire = self::homeVitals();
        $questionnaire['item'] = [
            $item('systolic-kpa', '8480-6', 'kPa'),
            $item('pulse', '8867-4', '/min'),
            $item('pulse-hz', '8867-4', 'Hz'),
            $item('saturation', '59408-5', null),
            $item('waist', '8280-0', 'cm'),
        ];
        $answer = static fn(string $linkId, float $value): array => ['linkId' => $linkId, 'answer' => [['valueDecimal' => $value]]];

        $observations = self::extract($questionnaire, ['item' => [
            $answer('systolic-kpa', 16),
            $answer('pulse', 72),
            $answer('pulse-hz', 1.2),
            $answer('saturation', 97),
            $answer('waist', 90),
        ]]);

        $this->assertCount(5, $observations);
        $this->assertNull(VitalSignColumns::columnFor($observations[4]), 'FHIR reads no waist from Vitals, so it stays an observation');
        $this->assertSame(['bps', '120.009869'], VitalSignColumns::columnFor($observations[0]), 'kilopascals in mmHg');
        $this->assertSame(['pulse', '72'], VitalSignColumns::columnFor($observations[1]));
        $this->assertNull(VitalSignColumns::columnFor($observations[2]), 'a rate in another unit stays an observation');
        $this->assertNull(VitalSignColumns::columnFor($observations[3]), 'a saturation with no unit stays an observation');
    }

    public function testEachAnswerIsIndexedInResponseOrderAcrossRepeatedGroups(): void
    {
        $questionnaire = [
            'extension' => [self::flag(true)],
            'item' => [['linkId' => 'visit', 'type' => 'group', 'repeats' => true, 'item' => [
                ['linkId' => 'pain', 'type' => 'integer', 'code' => [self::loinc('72514-3')]],
            ]]],
        ];
        $response = ['item' => [
            ['linkId' => 'visit', 'item' => [['linkId' => 'pain', 'answer' => [['valueInteger' => 4]]]]],
            ['linkId' => 'visit', 'item' => [['linkId' => 'pain', 'answer' => [['valueInteger' => 0]]]]],
        ]];

        $observations = self::extract($questionnaire, $response);

        $this->assertSame([[0, '4'], [1, '0']], array_map(fn(ExtractedObservation $o): array => [$o->answerIndex, $o->value], $observations));
    }

    public function testTextIsRecordedOnlyFromAnItemFlaggedItselfAndYesNoIsCoded(): void
    {
        $questionnaire = [
            'extension' => [self::flag(true)],
            'item' => [
                ['linkId' => 'smokes', 'type' => 'boolean', 'code' => [self::loinc('63581-3')]],
                ['linkId' => 'inherited', 'type' => 'string', 'code' => [self::loinc('11111-1')]],
                ['linkId' => 'own', 'type' => 'string', 'code' => [self::loinc('22222-2')], 'extension' => [self::flag(true)]],
                ['linkId' => 'uncoded', 'type' => 'integer'],
                ['linkId' => 'note', 'type' => 'display', 'code' => [self::loinc('33333-3')]],
            ],
        ];
        $response = ['item' => [
            ['linkId' => 'smokes', 'answer' => [['valueBoolean' => false]]],
            ['linkId' => 'inherited', 'answer' => [['valueString' => 'not recorded']]],
            ['linkId' => 'own', 'answer' => [['valueString' => 'recorded']]],
            ['linkId' => 'uncoded', 'answer' => [['valueInteger' => 3]]],
        ]];

        $observations = self::extract($questionnaire, $response);

        $this->assertCount(2, $observations);
        $this->assertSame([ExtractedValueType::Coding, 'LA32-8', 'No'], [$observations[0]->valueType, $observations[0]->value, $observations[0]->valueDisplay]);
        $this->assertSame([ExtractedValueType::Text, 'recorded'], [$observations[1]->valueType, $observations[1]->value]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function homeVitals(): array
    {
        $quantity = static fn(string $linkId, string $type, string $code, string $unit): array => [
            'linkId' => $linkId,
            'type' => $type,
            'code' => [self::loinc($code)],
            'extension' => [['url' => ObservationExtractionRules::UNIT_URL, 'valueCoding' => ['system' => 'http://unitsofmeasure.org', 'code' => $unit]]],
        ];

        return [
            'extension' => [self::flag(true), [
                'url' => ObservationExtractionRules::CATEGORY_URL,
                'valueCodeableConcept' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'vital-signs']]],
            ]],
            'item' => [
                ['linkId' => 'bp', 'type' => 'group', 'code' => [self::loinc('85354-9')], 'extension' => [self::flag(true)], 'item' => [
                    $quantity('systolic', 'integer', '8480-6', 'mm[Hg]'),
                    $quantity('diastolic', 'integer', '8462-4', 'mm[Hg]'),
                ]],
                $quantity('weight', 'quantity', '29463-7', 'kg'),
                $quantity('temperature', 'decimal', '8310-5', 'Cel'),
                $quantity('height', 'decimal', '8302-2', 'cm'),
                $quantity('glucose', 'integer', '2339-0', 'mg/dL'),
            ],
        ];
    }

    /**
     * @return array{url: string, valueBoolean: bool}
     */
    private static function flag(bool $on): array
    {
        return ['url' => ObservationExtractionRules::EXTRACT_URL, 'valueBoolean' => $on];
    }

    /**
     * @return array{system: string, code: string}
     */
    private static function loinc(string $code): array
    {
        return ['system' => 'http://loinc.org', 'code' => $code];
    }

    /**
     * @param list<ExtractedObservation> $observations
     */
    private static function byCode(array $observations, string $code): ExtractedObservation
    {
        foreach ($observations as $observation) {
            if ($observation->rule->code === $code) {
                return $observation;
            }
        }
        self::fail('No observation with code ' . $code);
    }

    /**
     * @param array<array-key, mixed> $questionnaire
     * @param array<array-key, mixed> $response
     * @return list<ExtractedObservation>
     */
    private static function extract(array $questionnaire, array $response): array
    {
        return ObservationExtractor::extract($questionnaire, $response, new NullLogger());
    }

    /**
     * The resource with its first top-level items' linkIds replaced.
     *
     * @param array<array-key, mixed> $resource
     * @param list<string> $linkIds
     * @return array<array-key, mixed>
     */
    private static function withLinkIds(array $resource, array $linkIds): array
    {
        $items = ObservationExtractionRules::list($resource['item'] ?? null);
        foreach ($linkIds as $index => $linkId) {
            $items[$index]['linkId'] = $linkId;
        }
        $resource['item'] = $items;

        return $resource;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function phq9(): array
    {
        return self::json('Questionnaire-phq-9-example.json');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function phq9Response(): array
    {
        return self::json('QuestionnaireResponse-phq-9-example.json');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::DATA . $file), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
