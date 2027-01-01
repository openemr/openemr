<?php

/**
 * One row of the patient dashboard's Prescriptions card.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\Rx\Prescription;

final readonly class PrescriptionCardRow
{
    public function __construct(
        public string $drug,
        public string $details,
        public string $quantity,
        public int $refills,
        public string $dateAdded,
    ) {
    }

    /**
     * The card lists only active prescriptions, in the order given.
     *
     * @param iterable<Prescription> $prescriptions
     * @return list<self>
     */
    public static function forActive(iterable $prescriptions): array
    {
        $rows = [];
        foreach ($prescriptions as $prescription) {
            if ($prescription->get_active() <= 0) {
                continue;
            }
            $rows[] = self::fromPrescription($prescription);
        }
        return $rows;
    }

    public static function fromPrescription(Prescription $prescription): self
    {
        return new self(
            $prescription->get_drug(),
            trim($prescription->get_size() . $prescription->get_unit_display() . ' ' . $prescription->get_dosage_display()),
            $prescription->get_quantity(),
            $prescription->get_refills(),
            $prescription->get_date_added(),
        );
    }
}
