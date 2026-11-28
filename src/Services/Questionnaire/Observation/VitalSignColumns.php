<?php

/**
 * Which form_vitals column a vital sign recorded from an answer goes in, and its value in the
 * units form_vitals stores (pounds, inches, degrees Fahrenheit).
 *
 * Only a quantity in the vital-signs category with a LOINC code below goes there, in a unit that
 * is the column's or converts to it. One in any other unit, or with none, stays an observation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

final readonly class VitalSignColumns
{
    public const CATEGORY = 'vital-signs';

    /** LOINC code => [form_vitals column, what is measured] */
    private const COLUMNS = [
        '8480-6' => ['bps', 'pressure'],
        '8462-4' => ['bpd', 'pressure'],
        '8867-4' => ['pulse', 'rate'],
        '9279-1' => ['respiration', 'rate'],
        '59408-5' => ['oxygen_saturation', 'percent'],
        '2708-6' => ['oxygen_saturation', 'percent'],
        '39156-5' => ['BMI', 'bmi'],
        '29463-7' => ['weight', 'mass'],
        '8302-2' => ['height', 'length'],
        // Not waist circumference (8280-0): FHIR reads no waist_circ from form_vitals, so it
        // stays an observation, which FHIR does read.
        '9843-4' => ['head_circ', 'length'],
        '8310-5' => ['temperature', 'temperature'],
    ];

    /** UCUM unit => factor to pounds */
    private const MASS = ['[lb_av]' => 1.0, 'lb' => 1.0, 'lbs' => 1.0, 'kg' => 2.20462262185, 'g' => 0.00220462262185];

    /** UCUM unit => factor to inches */
    private const LENGTH = ['[in_i]' => 1.0, 'in' => 1.0, '[ft_i]' => 12.0, 'cm' => 0.393700787402, 'mm' => 0.0393700787402, 'm' => 39.3700787402];

    /** what is measured => UCUM unit => factor to the column's unit */
    private const FACTORS = [
        'mass' => self::MASS,
        'length' => self::LENGTH,
        'pressure' => ['mm[Hg]' => 1.0, 'mmHg' => 1.0, 'kPa' => 7.50061682704],
        'rate' => ['/min' => 1.0, '{beats}/min' => 1.0, '{beat}/min' => 1.0, '{breaths}/min' => 1.0, '{breath}/min' => 1.0],
        'percent' => ['%' => 1.0],
        'bmi' => ['kg/m2' => 1.0, 'kg/m^2' => 1.0],
    ];

    /**
     * Every form_vitals column a recorded vital sign can go in.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_unique(array_column(self::COLUMNS, 0)));
    }

    /**
     * @return ?array{string, string} the column and the value to store in it; null when the
     *         observation is not a vital sign that form_vitals holds
     */
    public static function columnFor(ExtractedObservation $observation): ?array
    {
        $rule = $observation->rule;
        if (
            $observation->valueType !== ExtractedValueType::Quantity
            || $rule->category !== self::CATEGORY
            || $rule->codeSystem !== ObservationExtractor::LOINC
            || !isset(self::COLUMNS[$rule->code])
            || !is_numeric($observation->value)
        ) {
            return null;
        }
        [$column, $measured] = self::COLUMNS[$rule->code];
        $value = (float) $observation->value;
        $unit = $observation->unit ?? '';
        if ($measured === 'temperature') {
            $converted = match ($unit) {
                '[degF]', 'degF' => $value,
                'Cel' => $value * 9 / 5 + 32,
                default => null,
            };
        } else {
            $factor = self::FACTORS[$measured][$unit] ?? null;
            $converted = $factor === null ? null : $value * $factor;
        }

        return $converted === null ? null : [$column, self::format($converted)];
    }

    private static function format(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
