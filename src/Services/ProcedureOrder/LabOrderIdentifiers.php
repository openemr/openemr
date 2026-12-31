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
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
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
        $placerOrderNumber = self::parsePlacerOrderNumber($obr2Field, $componentSeparator);
        $fillerOrderNumber = Hl7Field::firstComponent($obr3Field, $componentSeparator);

        return new self(
            $placerOrderNumber,
            $fillerOrderNumber === '' ? null : $fillerOrderNumber,
        );
    }

    /**
     * The first component of an order-number field, or null when it is an
     * empty or all-zero placeholder.
     *
     * @param non-empty-string $componentSeparator
     */
    public static function parsePlacerOrderNumber(string $field, string $componentSeparator): ?string
    {
        $placerOrderNumber = Hl7Field::firstComponent($field, $componentSeparator);

        return self::isPlaceholderPlacer($placerOrderNumber) ? null : $placerOrderNumber;
    }

    /**
     * An empty or all-zero OBR-2 is a placeholder, not a placer order number.
     * A number with any other digit or letter in it is real, such as "000A".
     */
    public static function isPlaceholderPlacer(string $placerOrderNumber): bool
    {
        return $placerOrderNumber === '' || trim($placerOrderNumber, '0') === '';
    }

    /**
     * The placer order number as a positive procedure_order id when it is
     * digit-only. A bidirectional feed echoes our order id as the placer order
     * number; any other identifier cannot select one of our orders.
     */
    public function procedureOrderId(): ?int
    {
        return self::procedureOrderIdFromPlacer($this->placerOrderNumber);
    }

    public static function procedureOrderIdFromPlacer(?string $placerOrderNumber): ?int
    {
        if ($placerOrderNumber === null || !ctype_digit($placerOrderNumber)) {
            return null;
        }
        $orderId = (int) $placerOrderNumber;

        return $orderId > 0 ? $orderId : null;
    }

    public function hasPlacerOrderNumber(): bool
    {
        return $this->placerOrderNumber !== null;
    }
}
