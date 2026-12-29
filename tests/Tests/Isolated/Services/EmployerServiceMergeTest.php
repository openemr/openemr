<?php

/**
 * Isolated unit tests for EmployerService::mergeEmployerSnapshot().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\EmployerService;
use PHPUnit\Framework\TestCase;

final class EmployerServiceMergeTest extends TestCase
{
    public function testOmittedKeysKeepPriorValuesAndExplicitEmptyClears(): void
    {
        $old = [
            'name' => 'Acme',
            'occupation' => 'Nurse',
            'industry' => 'Health',
            'city' => 'Green Bay',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'occupation' => '',
            'city' => '0',
        ]);

        $this->assertSame('Acme', $merged['name']);
        $this->assertSame('', $merged['occupation']);
        $this->assertSame('Health', $merged['industry']);
        $this->assertSame('0', $merged['city']);
    }

    public function testOmittedEndDateClearedWhenStartDateIsEmpty(): void
    {
        $old = [
            'occupation' => 'Old',
            'start_date' => null,
            'end_date' => '2020-01-01',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'occupation' => 'Nurse',
        ]);

        $this->assertSame('Nurse', $merged['occupation']);
        $this->assertNull($merged['start_date']);
        $this->assertNull($merged['end_date']);
    }

    public function testExplicitEndDatePreservedEvenWhenStartDateIsEmpty(): void
    {
        $old = [
            'occupation' => 'Old',
            'start_date' => null,
            'end_date' => '2020-01-01',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'occupation' => 'Nurse',
            'end_date' => '2024-05-01',
        ]);

        $this->assertSame('2024-05-01', $merged['end_date']);
    }

    public function testOmittedEndDateKeptWhenStartDateIsPresent(): void
    {
        $old = [
            'occupation' => 'Old',
            'start_date' => '2019-01-01',
            'end_date' => '2020-01-01',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'occupation' => 'Nurse',
        ]);

        $this->assertSame('2019-01-01', $merged['start_date']);
        $this->assertSame('2020-01-01', $merged['end_date']);
    }

    public function testOmittedEndDateClearedWhenLaterStartDateWouldInvertTheRange(): void
    {
        $old = [
            'occupation' => 'Old',
            'start_date' => '2019-01-01',
            'end_date' => '2020-01-01',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'start_date' => '2021-06-01',
        ]);

        $this->assertSame('2021-06-01', $merged['start_date']);
        $this->assertNull($merged['end_date']);
    }

    public function testExplicitEndDateKeptWhenLaterStartDateIsPostedWithIt(): void
    {
        $old = [
            'occupation' => 'Old',
            'start_date' => '2019-01-01',
            'end_date' => '2020-01-01',
        ];

        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'start_date' => '2021-06-01',
            'end_date' => '2020-01-01',
        ]);

        $this->assertSame('2021-06-01', $merged['start_date']);
        $this->assertSame('2020-01-01', $merged['end_date']);
    }

    public function testMixedDatetimeAndDateFormatsPreserveValidRange(): void
    {
        $sameDay = EmployerService::mergeEmployerSnapshot(
            [
                'occupation' => 'Old',
                'start_date' => '2019-01-01 00:00:00',
                'end_date' => '2020-01-01',
            ],
            [
                'start_date' => '2020-01-01 00:00:00',
            ]
        );
        $this->assertSame('2020-01-01', $sameDay['end_date']);

        $isoVsMysql = EmployerService::mergeEmployerSnapshot(
            [
                'occupation' => 'Old',
                'start_date' => '2019-01-01 00:00:00',
                'end_date' => '2020-01-01 12:00:00',
            ],
            [
                'start_date' => '2020-01-01T08:00:00',
            ]
        );
        $this->assertSame('2020-01-01 12:00:00', $isoVsMysql['end_date']);

        $unpadded = EmployerService::mergeEmployerSnapshot(
            [
                'occupation' => 'Old',
                'start_date' => '2019-01-01',
                'end_date' => '2020-10-01',
            ],
            [
                'start_date' => '2020-6-1',
            ]
        );
        $this->assertSame('2020-10-01', $unpadded['end_date']);
    }

    public function testLaterDateClearsEarlierDatetimeEndDate(): void
    {
        $merged = EmployerService::mergeEmployerSnapshot(
            [
                'occupation' => 'Old',
                'start_date' => '2019-01-01 00:00:00',
                'end_date' => '2020-01-01 00:00:00',
            ],
            [
                'start_date' => '2021-06-01',
            ]
        );

        $this->assertSame('2021-06-01', $merged['start_date']);
        $this->assertNull($merged['end_date']);

        $localized = EmployerService::mergeEmployerSnapshot(
            [
                'occupation' => 'Old',
                'start_date' => '01/01/2020',
                'end_date' => '12/01/2020',
            ],
            [
                'start_date' => '01/15/2021',
            ]
        );
        $this->assertNull($localized['end_date']);
    }

    public function testBatchedEmployerSavePreservesExplicitEndDateWithEmptyStartDate(): void
    {
        $old = ['name' => 'Acme', 'start_date' => '2025-01-01', 'end_date' => null];
        $merged = EmployerService::mergeEmployerSnapshot($old, [
            'end_date' => '2026-01-15',
            'start_date' => '',
        ]);

        $this->assertSame('', $merged['start_date']);
        $this->assertSame('2026-01-15', $merged['end_date']);
    }

    public function testApplyPatientFieldsDistinguishesOmittedKeysAndPreservesZero(): void
    {
        $omitted = EmployerService::applyPatientFields(['name' => 'Acme'], ['fname' => 'Jane']);
        $this->assertArrayNotHasKey('occupation', $omitted);
        $this->assertArrayNotHasKey('industry', $omitted);

        $zero = EmployerService::applyPatientFields([], ['occupation' => '0', 'industry' => '0']);
        $this->assertSame('0', $zero['occupation']);
        $this->assertSame('0', $zero['industry']);

        $explicitEmpty = EmployerService::applyPatientFields([], ['occupation' => '', 'industry' => null]);
        $this->assertSame('', $explicitEmpty['occupation']);
        $this->assertSame('', $explicitEmpty['industry']);
    }
}
