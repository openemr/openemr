<?php

/**
 * The 997/999 acknowledgment report shows segment values as text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Edih997ReportTextTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/htmlspecialchars.inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/codes/edih_997_codes.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_997_error.php';
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function summaryFieldProvider(): array
    {
        return [
            'TA1 acknowledgment code' => ['ackcode'],
            'TA1 note code' => ['acknote'],
            'AK9 status' => ['ak901'],
            'AK9 sets submitted' => ['ak902'],
            'AK9 sets received' => ['ak903'],
            'AK9 sets accepted' => ['ak904'],
            'AK9 first error code' => ['ak905'],
            'AK9 last error code' => ['ak909'],
        ];
    }

    #[Test]
    #[DataProvider('summaryFieldProvider')]
    public function aSummaryValueIsShownAsText(string $field): void
    {
        $html = edih_997_err_report(['summary' => [$field => '<b data-seg>X</b>'], 'err' => []]);

        $this->assertStringNotContainsString('<b data-seg>', $html);
        $this->assertStringContainsString('&lt;b data-seg&gt;X&lt;/b&gt;', $html);
    }
}
