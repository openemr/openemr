<?php

/**
 * The placer and filler order numbers a lab reports for one OBR.
 *
 * The identifier is the first component of OBR-2 and OBR-3; the rest names the
 * assigning authority. An all-zero OBR-2 is a placeholder the lab may send
 * before it knows the real number, so it is not stored as an identifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Hl7\Hl7Field;

final readonly class LabOrderIdentifiers
{
    private function __construct(
        public ?string $placerOrderNumber,
        public ?string $fillerOrderNumber,
    ) {
    }

    /**
     * @param non-empty-string $componentSeparator
     */
    public static function fromObr(string $obr2Field, string $obr3Field, string $componentSeparator): self
    {
        $placerOrderNumber = Hl7Field::firstComponent($obr2Field, $componentSeparator);
        $fillerOrderNumber = Hl7Field::firstComponent($obr3Field, $componentSeparator);

        return new self(
            self::isPlaceholderPlacer($placerOrderNumber) ? null : $placerOrderNumber,
            $fillerOrderNumber === '' ? null : $fillerOrderNumber,
        );
    }

    /**
     * An empty or all-zero OBR-2 is a placeholder, not a placer order number.
     * A number with any other digit or letter in it is real, such as "000A".
     */
    public static function isPlaceholderPlacer(string $placerOrderNumber): bool
    {
        return $placerOrderNumber === '' || trim($placerOrderNumber, '0') === '';
    }

    public function hasPlacerOrderNumber(): bool
    {
        return $this->placerOrderNumber !== null;
    }
}
