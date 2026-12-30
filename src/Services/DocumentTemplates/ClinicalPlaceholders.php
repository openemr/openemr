<?php

/**
 * Values for the clinical document template placeholders, ready to insert into a document.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\DocumentTemplates;

final readonly class ClinicalPlaceholders
{
    private const KG_PER_LB = 0.45359237;
    private const CM_PER_IN = 2.54;

    public function __construct(
        private string $age,
        private string $weight,
        private string $height,
        private string $bmi,
        private string $providerName,
        private string $providerSpecialty,
    ) {
    }

    /**
     * Formats raw values as form_vitals stores them, in pounds and inches.
     *
     * @param array<mixed> $vitals row with weight, height and BMI columns
     * @param array<mixed> $provider users row with title, fname, mname, lname and specialty columns
     */
    public static function fromRecords(string $age, array $vitals, array $provider, bool $metric): self
    {
        $weight = self::positiveNumber($vitals['weight'] ?? null);
        $height = self::positiveNumber($vitals['height'] ?? null);
        $bmi = self::positiveNumber($vitals['BMI'] ?? null);

        return new self(
            $age,
            match (true) {
                $weight === null => '',
                $metric => self::measure($weight * self::KG_PER_LB, xl('kg')),
                default => self::measure($weight, xl('lb')),
            },
            match (true) {
                $height === null => '',
                $metric => self::measure($height * self::CM_PER_IN, xl('cm')),
                default => self::measure($height, xl('in')),
            },
            $bmi === null ? '' : self::number($bmi),
            self::joinNonEmpty($provider, 'title', 'fname', 'mname', 'lname'),
            self::joinNonEmpty($provider, 'specialty'),
        );
    }

    /**
     * Joins the non-empty string columns of a database row with single spaces.
     *
     * @param array<mixed> $row
     */
    public static function joinNonEmpty(array $row, string ...$columns): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        }
        return implode(' ', $parts);
    }

    /**
     * Encodes the characters that end an HTML attribute value, quoted or unquoted, as character
     * references, so a value placed inside an attribute stays one piece of data. Text content
     * renders the references the same as the characters. Leaves '&', '<' and '>' alone:
     * dataFixup() has already replaced them.
     */
    public static function encodeForHtmlAttribute(string $value): string
    {
        return strtr($value, [
            '"' => '&quot;',
            "'" => '&#039;',
            ' ' => '&#32;',
            "\t" => '&#9;',
            "\n" => '&#10;',
            "\f" => '&#12;',
            "\r" => '&#13;',
            '`' => '&#96;',
            '=' => '&#61;',
        ]);
    }

    public function value(ClinicalPlaceholder $placeholder): string
    {
        return match ($placeholder) {
            ClinicalPlaceholder::PatientAge => $this->age,
            ClinicalPlaceholder::PatientWeight => $this->weight,
            ClinicalPlaceholder::PatientHeight => $this->height,
            ClinicalPlaceholder::PatientBMI => $this->bmi,
            ClinicalPlaceholder::ProviderName => $this->providerName,
            ClinicalPlaceholder::ProviderSpecialty => $this->providerSpecialty,
        };
    }

    private static function positiveNumber(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float) $value;
        return $number > 0 ? $number : null;
    }

    private static function measure(float $value, string $unit): string
    {
        return self::number($value) . ' ' . $unit;
    }

    /**
     * Rounds to one decimal place and drops a trailing ".0".
     */
    private static function number(float $value): string
    {
        $rounded = number_format($value, 1, '.', '');
        return str_ends_with($rounded, '.0') ? substr($rounded, 0, -2) : $rounded;
    }
}
