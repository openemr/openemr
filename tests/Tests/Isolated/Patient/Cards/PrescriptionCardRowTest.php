<?php

/**
 * Isolated tests for the rows of the patient dashboard's Prescriptions card.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Patient\Cards\PrescriptionCardRow;
use OpenEMR\Rx\Prescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class PrescriptionCardRowTest extends TestCase
{
    #[Test]
    public function aRowShowsThePrescriptionsFields(): void
    {
        $row = PrescriptionCardRow::fromPrescription(
            $this->prescription('Lisinopril', active: 1, size: '10', unit: 'mg', dosage: '1 tablet daily', quantity: '30', refills: 2, dateAdded: '2026-12-01'),
        );

        $this->assertEquals(new PrescriptionCardRow('Lisinopril', '10mg 1 tablet daily', '30', 2, '2026-12-01'), $row);
    }

    #[Test]
    #[DataProvider('detailsCases')]
    public function detailsDropTheSpacesLeftByEmptyParts(string $size, string $unit, string $dosage, string $expected): void
    {
        $row = PrescriptionCardRow::fromPrescription($this->prescription('Drug', 1, $size, $unit, $dosage));

        $this->assertSame($expected, $row->details);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function detailsCases(): array
    {
        return [
            'only a dosage' => ['', '', '1.00 in', '1.00 in'],
            'only a size and unit' => ['5', 'ml', '', '5ml'],
            'nothing' => ['', '', '', ''],
        ];
    }

    #[Test]
    public function onlyActivePrescriptionsAreListedInTheGivenOrder(): void
    {
        $rows = PrescriptionCardRow::forActive([
            $this->prescription('Active first', active: 1),
            $this->prescription('Inactive', active: 0),
            $this->prescription('Active second', active: 1),
        ]);

        $this->assertSame(['Active first', 'Active second'], array_map(static fn (PrescriptionCardRow $row): string => $row->drug, $rows));
    }

    #[Test]
    public function aPatientWithNoActivePrescriptionsGetsNoRows(): void
    {
        $this->assertSame([], PrescriptionCardRow::forActive([]));
        $this->assertSame([], PrescriptionCardRow::forActive([$this->prescription('Stopped', active: 0)]));
    }

    private function prescription(
        string $drug,
        int $active,
        string $size = '',
        string $unit = '',
        string $dosage = '',
        string $quantity = '',
        int $refills = 0,
        string $dateAdded = '',
    ): Prescription {
        $prescription = $this->createStub(Prescription::class);
        $prescription->method('get_drug')->willReturn($drug);
        $prescription->method('get_active')->willReturn($active);
        $prescription->method('get_size')->willReturn($size);
        $prescription->method('get_unit_display')->willReturn($unit);
        $prescription->method('get_dosage_display')->willReturn($dosage);
        $prescription->method('get_quantity')->willReturn($quantity);
        $prescription->method('get_refills')->willReturn($refills);
        $prescription->method('get_date_added')->willReturn($dateAdded);
        return $prescription;
    }
}
