<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2016 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Enum\PlaceOfServiceEnum;

class POSRef
{
    public $pos_ref;

    public function __construct($state = "")
    {
        $this->pos_ref = [];
        $this->pos_ref = $this->init_pos();
        $this->pos_ref = array_merge($this->pos_ref, $this->state_overides($state));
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
    public function state_overides($state): array
    {
        $pos = [];
        switch (strtoupper((string) $state)) {
            case "CA":
                break;
            default:
                break;
        }

        return $pos;
    }

    public function get_pos_ref(): array
    {
        return $this->pos_ref;
    }

    /**
     * Get PlaceOfServiceEnum by code
     *
     * @param string $code The place of service code (e.g., "01", "11")
     * @return PlaceOfServiceEnum|null
     */
    public static function getEnumByCode(string $code): ?PlaceOfServiceEnum
    {
        return PlaceOfServiceEnum::fromCode($code);
    }

    /**
     * Get untranslated name for a code (useful for FHIR API)
     *
     * @param string $code The place of service code
     * @return string|null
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
     * @return string|null
     */
    public static function getDescription(string $code): ?string
    {
        $enum = self::getEnumByCode($code);
        return $enum?->getDescription();
    }
}
