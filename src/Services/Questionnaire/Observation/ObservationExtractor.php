<?php

/**
 * Turns a QuestionnaireResponse's answers into the observations its Questionnaire records.
 *
 * It reads only the two documents: no database and no globals.
 *
 * - Each answer to a recorded item is one observation, as SDC specifies; its index counts the
 *   item's answers in response order, across repetitions of the groups it is in, so the same
 *   answer gets the same index when the response is recorded again.
 * - A coded answer keeps its coding; a yes/no answer becomes LOINC LA33-6 Yes or LA32-8 No.
 * - A number is a quantity in the item's unit, or {score} for a calculated item.
 * - Text, dates and times are recorded only from an item flagged itself.
 * - A recorded group is a panel of its recorded descendants, and is left out when none of them
 *   was answered.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

use Psr\Log\LoggerInterface;

final readonly class ObservationExtractor
{
    public const LOINC = 'http://loinc.org';
    private const SCORE_UNIT = '{score}';
    private const TEXT_VALUES = ['valueString', 'valueDate', 'valueDateTime', 'valueTime', 'valueUri'];

    /**
     * @param array<array-key, mixed> $questionnaire
     * @param array<array-key, mixed> $response
     * @param LoggerInterface $logger told about items that are flagged but can't be recorded
     * @return list<ExtractedObservation>
     */
    public static function extract(array $questionnaire, array $response, LoggerInterface $logger): array
    {
        $rules = ObservationExtractionRules::fromQuestionnaire($questionnaire, $logger);
        if ($rules === []) {
            return [];
        }
        $counters = [];

        return self::walk(ObservationExtractionRules::list($response['item'] ?? null), $rules, $counters);
    }

    /**
     * @param list<array<array-key, mixed>> $items
     * @param array<string, ExtractionRule> $rules
     * @param array<string, int> $counters the next answer index of each linkId
     * @return list<ExtractedObservation>
     */
    private static function walk(array $items, array $rules, array &$counters): array
    {
        $observations = [];
        foreach ($items as $item) {
            $linkId = ObservationExtractionRules::string($item['linkId'] ?? null);
            $rule = $rules[$linkId] ?? null;
            if ($rule !== null && $rule->isGroup) {
                $index = self::nextIndex($counters, $linkId);
                $members = self::walk(ObservationExtractionRules::list($item['item'] ?? null), $rules, $counters);
                if ($members !== []) {
                    $observations[] = new ExtractedObservation($rule, $index, ExtractedValueType::Panel, members: $members);
                }
                continue;
            }
            array_push($observations, ...self::walk(ObservationExtractionRules::list($item['item'] ?? null), $rules, $counters));
            foreach (ObservationExtractionRules::list($item['answer'] ?? null) as $answer) {
                if ($rule !== null) {
                    $observation = self::fromAnswer($rule, $answer, self::nextIndex($counters, $linkId));
                    if ($observation !== null) {
                        $observations[] = $observation;
                    }
                }
                array_push($observations, ...self::walk(ObservationExtractionRules::list($answer['item'] ?? null), $rules, $counters));
            }
        }

        return $observations;
    }

    /**
     * @param array<string, int> $counters
     */
    private static function nextIndex(array &$counters, string $linkId): int
    {
        $index = $counters[$linkId] ?? 0;
        $counters[$linkId] = $index + 1;

        return $index;
    }

    /**
     * @param array<array-key, mixed> $answer
     */
    private static function fromAnswer(ExtractionRule $rule, array $answer, int $index): ?ExtractedObservation
    {
        $coding = $answer['valueCoding'] ?? null;
        if (is_array($coding)) {
            $code = ObservationExtractionRules::string($coding['code'] ?? null);
            $display = ObservationExtractionRules::string($coding['display'] ?? null);
            if ($code !== '') {
                return new ExtractedObservation(
                    $rule,
                    $index,
                    ExtractedValueType::Coding,
                    value: $code,
                    valueSystem: ObservationExtractionRules::string($coding['system'] ?? null),
                    valueDisplay: $display,
                );
            }

            return $rule->flaggedOnItem && $display !== ''
                ? new ExtractedObservation($rule, $index, ExtractedValueType::Text, value: $display)
                : null;
        }
        if (is_bool($answer['valueBoolean'] ?? null)) {
            [$code, $display] = $answer['valueBoolean'] ? ['LA33-6', 'Yes'] : ['LA32-8', 'No'];

            return new ExtractedObservation(
                $rule,
                $index,
                ExtractedValueType::Coding,
                value: $code,
                valueSystem: self::LOINC,
                valueDisplay: $display,
            );
        }
        foreach (['valueInteger', 'valueDecimal'] as $key) {
            $number = self::number($answer[$key] ?? null);
            if ($number !== null) {
                return new ExtractedObservation(
                    $rule,
                    $index,
                    ExtractedValueType::Quantity,
                    value: $number,
                    unit: $rule->unit ?? ($rule->isScore ? self::SCORE_UNIT : null),
                );
            }
        }
        $quantity = $answer['valueQuantity'] ?? null;
        if (is_array($quantity)) {
            $number = self::number($quantity['value'] ?? null);
            if ($number === null) {
                return null;
            }
            $unit = ObservationExtractionRules::string($quantity['code'] ?? null);
            if ($unit === '') {
                $unit = ObservationExtractionRules::string($quantity['unit'] ?? null);
            }

            return new ExtractedObservation(
                $rule,
                $index,
                ExtractedValueType::Quantity,
                value: $number,
                unit: $unit !== '' ? $unit : $rule->unit,
            );
        }
        if (!$rule->flaggedOnItem) {
            return null;
        }
        foreach (self::TEXT_VALUES as $key) {
            $text = trim(ObservationExtractionRules::string($answer[$key] ?? null));
            if ($text !== '') {
                return new ExtractedObservation($rule, $index, ExtractedValueType::Text, value: $text);
            }
        }

        return null;
    }

    private static function number(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value) && is_finite($value)) {
            return (string) $value;
        }

        return null;
    }
}
