<?php

/**
 * Isolated tests for the clinical information box of a printed lab requisition.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Services\ProcedureOrder\RequisitionClinicalInformation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequisitionClinicalInformationIsolatedTest extends TestCase
{
    private const PAP_ROWS = '<tr><td>Pregnant:</td><td>0</td></tr>';

    #[Test]
    public function printsTheHistoryAloneWithoutPapAnswers(): void
    {
        $this->assertSame(
            '<tr><td style="width:36%;text-align:right;">Prior LEEP</td><td style="width:64%;padding-left:8px;">&nbsp;</td></tr>',
            RequisitionClinicalInformation::tableRows('Prior LEEP', '')
        );
    }

    #[Test]
    public function printsTheHistoryAboveThePapAnswers(): void
    {
        $this->assertSame(
            '<tr><td style="width:36%;text-align:right;">Clinical Information:</td><td style="width:64%;padding-left:8px;">Prior LEEP</td></tr>'
                . self::PAP_ROWS,
            RequisitionClinicalInformation::tableRows('Prior LEEP', self::PAP_ROWS)
        );
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blankHistories(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ['  '],
        ];
    }

    #[Test]
    #[DataProvider('blankHistories')]
    public function printsOnlyThePapAnswersWithoutAHistory(string $history): void
    {
        $this->assertSame(self::PAP_ROWS, RequisitionClinicalInformation::tableRows($history, self::PAP_ROWS));
    }
}
