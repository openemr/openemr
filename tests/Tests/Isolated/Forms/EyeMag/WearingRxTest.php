<?php

/**
 * Telling a stored glasses prescription from the blank Rx #1 every eye form saves.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\WearingRx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WearingRxTest extends TestCase
{
    /**
     * A row as the database returns it with nothing entered: blanks, NULLs,
     * and the acuities and comments, which are not part of the prescription.
     *
     * @return array<string, string|null>
     */
    private static function blankRow(): array
    {
        $row = array_fill_keys(WearingRx::LENS_COLUMNS, '');
        $row['ODHPD'] = null;
        $row['OSVBASE'] = null;
        return $row + ['RX_NUMBER' => '1', 'ODVA' => '', 'OSVA' => '', 'COMMENTS' => '', 'RX_TYPE' => '0'];
    }

    public function testABlankRowHasNoPrescription(): void
    {
        $this->assertFalse(WearingRx::hasLensValues(self::blankRow()));
    }

    public function testAcuitiesAndCommentsAloneAreNotAPrescription(): void
    {
        $row = ['ODVA' => '20/20', 'OSVA' => '20/25', 'COMMENTS' => 'old glasses', 'RX_TYPE' => '3'] + self::blankRow();

        $this->assertFalse(WearingRx::hasLensValues($row));
    }

    public function testSpacesAreBlank(): void
    {
        $this->assertFalse(WearingRx::hasLensValues(['OSSPH' => '  '] + self::blankRow()));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lensValueProvider(): array
    {
        return [
            'right sphere' => ['ODSPH', '-1.00'],
            'left sphere only' => ['OSSPH', '+2.25'],
            'plano written as 0' => ['ODSPH', '0'],
            'left cylinder' => ['OSCYL', '-0.50'],
            'right axis' => ['ODAXIS', '090'],
            'left add' => ['OSADD', '+2.50'],
            'right mid add' => ['ODMIDADD', '+1.25'],
            'right horizontal prism' => ['ODHPD', '2'],
            'left horizontal prism base' => ['OSHBASE', 'BI'],
            'right vertical prism' => ['ODVPD', '1.5'],
            'left vertical prism base' => ['OSVBASE', 'BU'],
        ];
    }

    #[DataProvider('lensValueProvider')]
    public function testAnyLensValueIsAPrescription(string $column, string $value): void
    {
        $this->assertTrue(WearingRx::hasLensValues([$column => $value] + self::blankRow()));
    }

    /**
     * @return array<string, array{array<string, string|null>, 'OD'|'OS', string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function prismProvider(): array
    {
        return [
            'none' => [[], 'OD', ''],
            'horizontal' => [['ODHPD' => '2', 'ODHBASE' => 'BI'], 'OD', '2 BI'],
            'vertical' => [['OSVPD' => '1.5', 'OSVBASE' => 'BU'], 'OS', '1.5 BU'],
            'both' => [['ODHPD' => '2', 'ODHBASE' => 'BO', 'ODVPD' => '1', 'ODVBASE' => 'BD'], 'OD', '2 BO, 1 BD'],
            'power with no base' => [['OSHPD' => ' 3 ', 'OSHBASE' => null], 'OS', '3'],
            'the other eye only' => [['OSHPD' => '2', 'OSHBASE' => 'BI'], 'OD', ''],
        ];
    }

    /**
     * @param array<string, string|null> $row
     * @param 'OD'|'OS' $eye
     */
    #[DataProvider('prismProvider')]
    public function testPrismIsWrittenAsOnAPrescription(array $row, string $eye, string $expected): void
    {
        $this->assertSame($expected, WearingRx::prism($row, $eye));
    }

    /**
     * @return array<string, array{array<string, int|string|null>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function shownOnReportProvider(): array
    {
        $blank = self::blankRow();
        return [
            'blank Rx 1' => [$blank, false],
            'Rx 1 with a lens value' => [['ODSPH' => '-1.00'] + $blank, true],
            'Rx 1 with only a comment' => [['COMMENTS' => 'OTC readers, power unknown'] + $blank, true],
            'Rx 1 with only acuities, shown with the other acuities' => [['ODVA' => '20/20', 'OSVA' => '20/25'] + $blank, false],
            'Rx 1 numbered as an int' => [['RX_NUMBER' => 1, 'ODNEARVA' => 'J1'] + $blank, false],
            'Rx 2 with only acuities' => [['RX_NUMBER' => '2', 'OSVA' => '20/30'] + $blank, true],
            'Rx 3 with only a near acuity, numbered as an int' => [['RX_NUMBER' => 3, 'OSNEARVA' => 'J2'] + $blank, true],
            'blank Rx 2' => [['RX_NUMBER' => '2'] + $blank, false],
        ];
    }

    /**
     * @param array<string, int|string|null> $row
     */
    #[DataProvider('shownOnReportProvider')]
    public function testRowsTheReportLists(array $row, bool $expected): void
    {
        $this->assertSame($expected, WearingRx::isShownOnReport($row));
    }

    public function testMissingColumnsAreBlank(): void
    {
        $this->assertFalse(WearingRx::hasLensValues([]));
        $this->assertTrue(WearingRx::hasLensValues(['ODSPH' => '-1.00']));
    }
}
