<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\BC\Deprecation;
use OpenEMR\Common\Enum\PlaceOfServiceEnum;

class POSRef
{
    public $pos_ref;

    /**
     * @param mixed $state deprecated since 8.7.0 and ignored, because no state has ever had
     *                     overrides; scheduled for removal no earlier than 8.8.0
     */
    public function __construct($state = "")
    {
        $this->pos_ref = $this->init_pos();
        if ($state !== '') {
            Deprecation::emit('Passing a state to POSRef is deprecated and has no effect; a release no earlier than 8.8.0 removes the parameter.');
        }
    }

    public function init_pos(): array
    {
        $pos = [];

        // Iterate through all PlaceOfServiceEnum cases and build the array
        // AI Generated
        foreach (PlaceOfServiceEnum::cases() as $posEnum) {
            $pos[] = [
                "code" => $posEnum->value,
                 "title" => $posEnum->getTranslatedTitle(),
                "description" => $posEnum->getDescription(),
                "enum" => $posEnum  // Include the enum for easy access to untranslated values
            ];
        }
        // End AI Generated

        return $pos;
    }
    /**
     * @deprecated since 8.7.0; nothing replaces it, because no state has ever had overrides.
     *             Scheduled for removal no earlier than 8.8.0.
     * @param mixed $state ignored
     * @return array{}
     */
    public function state_overides($state): array
    {
        Deprecation::emit('POSRef::state_overides() is deprecated and always returns an empty array; nothing replaces it.');
        return [];
    }

    public function get_pos_ref(): array
    {
        return $this->pos_ref;
    }

    /**
     * Get PlaceOfServiceEnum by code
     *
     * @param string $code The place of service code (e.g., "01", "11")
     */
    public static function getEnumByCode(string $code): ?PlaceOfServiceEnum
    {
        return PlaceOfServiceEnum::fromCode($code);
    }

    /**
     * Get untranslated name for a code (useful for FHIR API)
     *
     * @param string $code The place of service code
     */
    public static function getUntranslatedName(string $code): ?string
    {
        $enum = self::getEnumByCode($code);
        return $enum?->getName();
    }

    /**
     * Get description for a code (useful for FHIR API)
     *
     * @param string $code The place of service code
     */
    public static function getDescription(string $code): ?string
    {
        $enum = self::getEnumByCode($code);
        return $enum?->getDescription();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(POSRef::class, 'POSRef');
