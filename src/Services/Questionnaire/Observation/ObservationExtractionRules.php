<?php

/**
 * Reads which items of a Questionnaire are recorded as observations, from its SDC
 * Observation-based extraction flags.
 *
 * An item is recorded when it has a code and is flagged with sdc-questionnaire-observationExtract,
 * on itself, on a group it is in, or on the Questionnaire. The nearest flag wins, so an item can
 * turn off a flag it inherits. A group is recorded as a panel only when it has a code and is
 * flagged itself. The category comes from sdc-questionnaire-observationExtractCategory, the
 * nearest one again, and is survey when none is given; the unit comes from questionnaire-unit.
 * Display items are never recorded, and neither is an item whose linkId is longer than
 * form_observation can store, since a cut linkId would no longer match its answers.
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

final readonly class ObservationExtractionRules
{
    public const EXTRACT_URL = 'http://hl7.org/fhir/uv/sdc/StructureDefinition/sdc-questionnaire-observationExtract';
    public const CATEGORY_URL = 'http://hl7.org/fhir/uv/sdc/StructureDefinition/sdc-questionnaire-observationExtractCategory';
    public const UNIT_URL = 'http://hl7.org/fhir/StructureDefinition/questionnaire-unit';
    public const CALCULATED_URL = 'http://hl7.org/fhir/uv/sdc/StructureDefinition/sdc-questionnaire-calculatedExpression';

    private const DEFAULT_CATEGORY = 'survey';

    /** The width of form_observation.questionnaire_item_link_id, a varbinary(255). */
    public const MAX_LINK_ID_BYTES = 255;

    private const OBSERVATION_CATEGORY_SYSTEM = 'http://terminology.hl7.org/CodeSystem/observation-category';
    private const US_CORE_CATEGORY_SYSTEM = 'http://hl7.org/fhir/us/core/CodeSystem/us-core-category';

    /** http://terminology.hl7.org/CodeSystem/observation-category codes */
    private const OBSERVATION_CATEGORIES = ['social-history', 'vital-signs', 'imaging', 'laboratory', 'procedure', 'survey', 'exam', 'therapy', 'activity'];

    /**
     * http://hl7.org/fhir/us/core/CodeSystem/us-core-category codes. US Core's screening and
     * assessment observations carry one of these beside the survey category, not instead of it.
     */
    private const US_CORE_CATEGORIES = ['sdoh', 'functional-status', 'disability-status', 'cognitive-status', 'treatment-intervention-preference', 'care-experience-preference', 'observation-adi-documentation'];

    /**
     * The rules for the items the Questionnaire records, by linkId.
     *
     * @param array<array-key, mixed> $questionnaire
     * @param LoggerInterface $logger told about items that are flagged but can't be recorded
     * @return array<string, ExtractionRule>
     */
    public static function fromQuestionnaire(array $questionnaire, LoggerInterface $logger): array
    {
        $rules = [];
        self::collect(
            self::list($questionnaire['item'] ?? null),
            self::flag($questionnaire) ?? false,
            self::category($questionnaire) ?? [self::DEFAULT_CATEGORY, null],
            $rules,
            $logger
        );

        return $rules;
    }

    /**
     * @param list<array<array-key, mixed>> $items
     * @param array{string, ?string} $inheritedCategory the category and US Core category
     * @param array<string, ExtractionRule> $rules
     */
    private static function collect(array $items, bool $inheritedFlag, array $inheritedCategory, array &$rules, LoggerInterface $logger): void
    {
        foreach ($items as $item) {
            $linkId = self::string($item['linkId'] ?? null);
            $type = self::string($item['type'] ?? null);
            if ($linkId === '' || $type === 'display') {
                continue;
            }
            $ownFlag = self::flag($item);
            $flag = $ownFlag ?? $inheritedFlag;
            $category = self::category($item) ?? $inheritedCategory;
            $isGroup = $type === 'group';
            $coding = self::firstCoding($item['code'] ?? null);
            $recorded = $isGroup ? $ownFlag === true : $flag;
            if ($recorded && $coding !== null && strlen($linkId) > self::MAX_LINK_ID_BYTES) {
                $logger->warning(
                    'A questionnaire item was not recorded as an observation: its linkId is longer than the ' . self::MAX_LINK_ID_BYTES . ' bytes an observation can store.',
                    ['linkId' => substr($linkId, 0, 64) . '...', 'bytes' => strlen($linkId)]
                );
                $recorded = false;
            }
            if ($recorded && $coding !== null && !isset($rules[$linkId])) {
                $rules[$linkId] = new ExtractionRule(
                    linkId: $linkId,
                    codeSystem: $coding['system'],
                    code: $coding['code'],
                    display: $coding['display'] !== '' ? $coding['display'] : self::string($item['text'] ?? null),
                    category: $category[0],
                    unit: self::unit($item),
                    isScore: self::extension($item, self::CALCULATED_URL) !== null,
                    flaggedOnItem: $ownFlag === true,
                    isGroup: $isGroup,
                    usCoreCategory: $category[1],
                );
            }
            self::collect(self::list($item['item'] ?? null), $flag, $category, $rules, $logger);
        }
    }

    /**
     * The element's own observationExtract flag; null when it has none.
     *
     * @param array<array-key, mixed> $element
     */
    private static function flag(array $element): ?bool
    {
        $extension = self::extension($element, self::EXTRACT_URL);

        return $extension !== null && is_bool($extension['valueBoolean'] ?? null) ? $extension['valueBoolean'] : null;
    }

    /**
     * The element's own observationExtractCategory, as the observation category and the US Core
     * category; null when it has none this can record.
     *
     * A US Core category (sdoh, functional-status and the rest) is recorded as a survey that
     * carries it, as US Core's screening and assessment profile asks. An observation-category
     * code is recorded as itself. A code in neither system is ignored, so the nearest category
     * above applies.
     *
     * @param array<array-key, mixed> $element
     * @return ?array{string, ?string}
     */
    private static function category(array $element): ?array
    {
        $extension = self::extension($element, self::CATEGORY_URL);
        if ($extension === null) {
            return null;
        }
        $concept = $extension['valueCodeableConcept'] ?? null;
        foreach (self::list(is_array($concept) ? ($concept['coding'] ?? null) : null) as $coding) {
            $code = self::string($coding['code'] ?? null);
            // A coding names its system; one that names none is read as the system its code
            // belongs to, since the two systems share no code.
            $system = self::string($coding['system'] ?? null);
            if (in_array($system, ['', self::US_CORE_CATEGORY_SYSTEM], true) && in_array($code, self::US_CORE_CATEGORIES, true)) {
                return [self::DEFAULT_CATEGORY, $code];
            }
            if (in_array($system, ['', self::OBSERVATION_CATEGORY_SYSTEM], true) && in_array($code, self::OBSERVATION_CATEGORIES, true)) {
                return [$code, null];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $item
     */
    private static function unit(array $item): ?string
    {
        $extension = self::extension($item, self::UNIT_URL);
        $coding = $extension !== null ? ($extension['valueCoding'] ?? null) : null;
        if (!is_array($coding)) {
            return null;
        }
        $unit = self::string($coding['code'] ?? null);
        if ($unit === '') {
            $unit = self::string($coding['display'] ?? null);
        }

        return $unit !== '' ? $unit : null;
    }

    /**
     * The first coding with a code.
     *
     * @return ?array{system: string, code: string, display: string}
     */
    private static function firstCoding(mixed $codings): ?array
    {
        foreach (self::list($codings) as $coding) {
            $code = self::string($coding['code'] ?? null);
            if ($code !== '') {
                return [
                    'system' => self::string($coding['system'] ?? null),
                    'code' => $code,
                    'display' => self::string($coding['display'] ?? null),
                ];
            }
        }

        return null;
    }

    /**
     * The element's first extension with the url.
     *
     * @param array<array-key, mixed> $element
     * @return ?array<array-key, mixed>
     */
    private static function extension(array $element, string $url): ?array
    {
        foreach (self::list($element['extension'] ?? null) as $extension) {
            if (($extension['url'] ?? null) === $url) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * The arrays in a JSON array; anything else is empty.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    public static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
