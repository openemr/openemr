<?php

/**
 * Document template placeholders for patient age, recent vitals, and the treating provider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\DocumentTemplates;

enum ClinicalPlaceholder: string
{
    case PatientAge = '{PatientAge}';
    case PatientWeight = '{PatientWeight}';
    case PatientHeight = '{PatientHeight}';
    case PatientBMI = '{PatientBMI}';
    case ProviderName = '{ProviderName}';
    case ProviderSpecialty = '{ProviderSpecialty}';

    /**
     * The placeholder that starts at $offset in $text, if any.
     */
    public static function at(string $text, int $offset): ?self
    {
        foreach (self::cases() as $placeholder) {
            if (substr($text, $offset, strlen($placeholder->value)) === $placeholder->value) {
                return $placeholder;
            }
        }
        return null;
    }

    /**
     * The label shown before the value inside a {GRP} section.
     */
    public function label(): string
    {
        return match ($this) {
            self::PatientAge => xl('Age'),
            self::PatientWeight => xl('Weight'),
            self::PatientHeight => xl('Height'),
            self::PatientBMI => xl('BMI'),
            self::ProviderName => xl('Provider'),
            self::ProviderSpecialty => xl('Specialty'),
        };
    }
}
