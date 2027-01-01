<?php

/**
 * Isolated tests for the row order of the day sheet report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\DaySheet;

use OpenEMR\Billing\DaySheet\DaySheetReportService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class DaySheetReportServiceTest extends TestCase
{
    #[Test]
    public function groupsAreInNaturalOrderAndKeepTheirRowsTogetherInOrder(): void
    {
        $rows = [
            ['pid' => '7', 'fulname' => 'Room 10', 'code' => 'a'],
            ['pid' => '3', 'fulname' => 'Room 9', 'code' => 'b'],
            ['pid' => '7', 'fulname' => 'Room 10', 'code' => 'c'],
            ['pid' => '3', 'fulname' => 'Room 9', 'code' => 'd'],
        ];

        $this->assertSame(['b', 'd', 'a', 'c'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname')));
    }

    #[Test]
    public function patientsWithTheSameNameStaySeparate(): void
    {
        $rows = [
            ['pid' => '7', 'fulname' => 'Doe Jane', 'code' => 'a'],
            ['pid' => '3', 'fulname' => 'Doe Jane', 'code' => 'b'],
            ['pid' => '7', 'fulname' => 'Doe Jane', 'code' => 'c'],
        ];

        $this->assertSame(['a', 'c', 'b'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname')));
    }

    #[Test]
    public function aGroupSortsByTheValueInItsLastRow(): void
    {
        $rows = [
            ['pid' => '1', 'fulname' => 'Alpha', 'code' => 'a'],
            ['pid' => '2', 'fulname' => 'Beta', 'code' => 'b'],
            ['pid' => '1', 'fulname' => 'Gamma', 'code' => 'c'],
        ];

        $this->assertSame(['b', 'a', 'c'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname')));
    }

    #[Test]
    public function aMissingNameSortsFirst(): void
    {
        $rows = [
            ['pid' => '1', 'fulname' => 'Alpha', 'code' => 'a'],
            ['pid' => '2', 'fulname' => null, 'code' => 'b'],
        ];

        $this->assertSame(['b', 'a'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname')));
    }

    #[Test]
    public function aDescendingSortIsNotNatural(): void
    {
        $rows = [
            ['pid' => '1', 'fulname' => 'Room 10', 'code' => 'a'],
            ['pid' => '2', 'fulname' => 'Room 9', 'code' => 'b'],
            ['pid' => '3', 'fulname' => 'Room 1', 'code' => 'c'],
        ];

        $this->assertSame(['b', 'a', 'c'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname', true)));
    }

    #[Test]
    public function floatAndBooleanIndexesGroupLikeArrayKeys(): void
    {
        $rows = [
            ['pid' => 2.0, 'fulname' => 'Beta', 'code' => 'a'],
            ['pid' => true, 'fulname' => 'Alpha', 'code' => 'b'],
            ['pid' => '2', 'fulname' => 'Beta', 'code' => 'c'],
        ];

        $this->assertSame(['b', 'a', 'c'], $this->codes(DaySheetReportService::sortGroups($rows, 'pid', 'fulname')));
    }

    #[Test]
    public function noRowsGiveNoRows(): void
    {
        $this->assertSame([], DaySheetReportService::sortGroups([], 'pid', 'fulname'));
    }

    /**
     * @param list<array<mixed>> $rows
     * @return list<mixed>
     */
    private function codes(array $rows): array
    {
        return array_column($rows, 'code');
    }
}
